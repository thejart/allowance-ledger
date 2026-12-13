<?php

/**
 * Stores posted bank transactions and their 1:1 links to ledger entries.
 *
 * A bank transaction is in exactly one of three states:
 *   unreconciled  ledger_id is null and dismissed_at is null
 *   matched       ledger_id points at a ledger entry
 *   dismissed     dismissed_at is set (transfers, fees, interest... things
 *                 that never go in the ledger)
 *
 * Matching never touches the ledger's own `cleared` flag; clearing stays a
 * manual step on the ledger page.
 */
class BankTransactionManager
{
	const RECENT_LIMIT = 50;

	protected $pdo;
	protected $table;
	protected $ledgerTable;

	/**
	 * @param PDO $pdo
	 * @param string $ledgerTable
	 * @param string $table
	 */
	public function __construct(PDO $pdo, $ledgerTable = 'ledger', $table = 'bank_transaction')
	{
		$this->pdo = $pdo;
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->ledgerTable = $ledgerTable;
		$this->table = $table;
	}

	/**
	 * Insert parsed transactions, skipping any whose uid is already stored.
	 *
	 * @param array[] $transactions from BankCsvParser::parse()
	 * @return int[] [inserted, skipped]
	 */
	public function importTransactions(array $transactions)
	{
		$query = $this->pdo->prepare("
			insert into {$this->table}
			(uid, bank_txn_number, posted_date, purchase_date, amount, type, memo, balance, check_number)
			values (:uid, :bank_txn_number, :posted_date, :purchase_date, :amount, :type, :memo, :balance, :check_number)
			on duplicate key update uid = uid
		");
		$inserted = 0;
		$this->pdo->beginTransaction();
		try {
			foreach ($transactions as $t) {
				$query->execute([
					':uid' => $t['uid'],
					':bank_txn_number' => $t['bank_txn_number'],
					':posted_date' => $t['posted_date'],
					':purchase_date' => $t['purchase_date'],
					':amount' => $t['amount'],
					':type' => $t['type'],
					':memo' => mb_substr($t['memo'], 0, 255),
					':balance' => $t['balance'],
					':check_number' => $t['check_number'],
				]);
				// 1 = inserted, 0 = duplicate uid left untouched
				$inserted += $query->rowCount() === 1 ? 1 : 0;
			}
			$this->pdo->commit();
		} catch (Exception $e) {
			$this->pdo->rollBack();
			throw $e;
		}
		return [$inserted, count($transactions) - $inserted];
	}

	/**
	 * @param int $id
	 * @return stdClass|null
	 */
	public function retrieveBankTransaction($id)
	{
		$query = $this->pdo->prepare("select * from {$this->table} where id = :id");
		$query->execute([':id' => $id]);
		$row = $query->fetch(PDO::FETCH_ASSOC);
		return $row ? $this->convertRowToObject($row) : null;
	}

	/**
	 * @return stdClass[] newest first
	 */
	public function retrieveUnreconciled()
	{
		$query = $this->pdo->query("
			select * from {$this->table}
			where ledger_id is null and dismissed_at is null
			order by posted_date desc, id desc
		");
		return array_map([$this, 'convertRowToObject'], $query->fetchAll(PDO::FETCH_ASSOC));
	}

	/**
	 * @return int
	 */
	public function countUnreconciled()
	{
		return (int)$this->pdo->query("
			select count(*) from {$this->table}
			where ledger_id is null and dismissed_at is null
		")->fetchColumn();
	}

	/**
	 * Matched and dismissed transactions, newest first, with the matched
	 * ledger entry's description/amount/time joined in.
	 *
	 * @param int $limit
	 * @return stdClass[]
	 */
	public function retrieveRecentlyReconciled($limit = self::RECENT_LIMIT)
	{
		$query = $this->pdo->prepare("
			select b.*, l.description ledger_description, l.amount ledger_amount,
				l.time ledger_time, l.cleared ledger_cleared
			from {$this->table} b
			left join {$this->ledgerTable} l on l.id = b.ledger_id
			where b.ledger_id is not null or b.dismissed_at is not null
			order by b.posted_date desc, b.id desc
			limit :limit
		");
		$query->bindValue(':limit', (int)$limit, PDO::PARAM_INT);
		$query->execute();
		return array_map([$this, 'convertRowToObject'], $query->fetchAll(PDO::FETCH_ASSOC));
	}

	/**
	 * Ledger entries not yet matched to any bank transaction, in a date
	 * range: the pool suggestions are drawn from.
	 *
	 * @param string $startDate Y-m-d
	 * @param string $endDate Y-m-d, inclusive
	 * @return array[] raw rows: id, credit, description, amount, time, cleared
	 */
	public function retrieveUnmatchedLedgerEntries($startDate, $endDate)
	{
		$query = $this->pdo->prepare("
			select l.id, l.credit, l.description, l.amount, l.time, l.cleared
			from {$this->ledgerTable} l
			left join {$this->table} b on b.ledger_id = l.id
			where b.id is null
			and l.time >= :startDate
			and l.time < :endDate + interval 1 day
			order by l.time desc
		");
		$query->execute([':startDate' => $startDate, ':endDate' => $endDate]);
		return $query->fetchAll(PDO::FETCH_ASSOC);
	}

	/**
	 * Unmatched ledger entries for the manual "pick another" list: same
	 * direction (debit/credit) as the bank transaction, within 45 days
	 * of it, closest amount first, optionally filtered by description.
	 *
	 * @param stdClass $bank
	 * @param string $searchTerm
	 * @param int $limit
	 * @return array[] raw ledger rows
	 */
	public function searchLedgerCandidates($bank, $searchTerm = '', $limit = 25)
	{
		$queryString = "
			select l.id, l.credit, l.description, l.amount, l.time, l.cleared
			from {$this->ledgerTable} l
			left join {$this->table} b on b.ledger_id = l.id
			where b.id is null
			and l.credit = :credit
			and l.time between :date - interval 45 day and :date2 + interval 45 day
		";
		if ($searchTerm !== '') {
			$queryString .= " and l.description like :searchTerm";
		}
		$queryString .= "
			order by abs(l.amount - :amount), abs(datediff(l.time, :date3))
			limit :limit
		";
		$query = $this->pdo->prepare($queryString);
		$date = $bank->purchase_date ?: $bank->posted_date;
		$query->bindValue(':credit', $bank->amount > 0 ? 1 : 0, PDO::PARAM_INT);
		$query->bindValue(':date', $date);
		$query->bindValue(':date2', $date);
		$query->bindValue(':date3', $date);
		$query->bindValue(':amount', abs($bank->amount));
		$query->bindValue(':limit', (int)$limit, PDO::PARAM_INT);
		if ($searchTerm !== '') {
			$query->bindValue(':searchTerm', '%'. str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $searchTerm). '%');
		}
		$query->execute();
		return $query->fetchAll(PDO::FETCH_ASSOC);
	}

	/**
	 * Link a bank transaction to a ledger entry.  Fails (returns false) when
	 * either side is already matched; the unique key on ledger_id is the
	 * final word on 1:1, even with two browser tabs racing.
	 *
	 * @param int $bankId
	 * @param int $ledgerId
	 * @return bool
	 */
	public function match($bankId, $ledgerId)
	{
		try {
			$query = $this->pdo->prepare("
				update {$this->table}
				set ledger_id = :ledgerId, dismissed_at = null
				where id = :bankId and ledger_id is null
			");
			$query->execute([':ledgerId' => $ledgerId, ':bankId' => $bankId]);
			return $query->rowCount() === 1;
		} catch (PDOException $e) {
			// 23000: duplicate ledger_id, or a ledger id that doesn't exist (FK)
			if ($e->getCode() == 23000) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * @param int $bankId
	 * @return bool
	 */
	public function unmatch($bankId)
	{
		$query = $this->pdo->prepare("
			update {$this->table} set ledger_id = null
			where id = :bankId and ledger_id is not null
		");
		$query->execute([':bankId' => $bankId]);
		return $query->rowCount() === 1;
	}

	/**
	 * @param int $bankId
	 * @return bool
	 */
	public function dismiss($bankId)
	{
		$query = $this->pdo->prepare("
			update {$this->table} set dismissed_at = now()
			where id = :bankId and ledger_id is null and dismissed_at is null
		");
		$query->execute([':bankId' => $bankId]);
		return $query->rowCount() === 1;
	}

	/**
	 * @param int $bankId
	 * @return bool
	 */
	public function undismiss($bankId)
	{
		$query = $this->pdo->prepare("
			update {$this->table} set dismissed_at = null
			where id = :bankId and dismissed_at is not null
		");
		$query->execute([':bankId' => $bankId]);
		return $query->rowCount() === 1;
	}

	/**
	 * @param int[] $ledgerIds
	 * @return stdClass[] bank transactions keyed by the ledger id they match
	 */
	public function retrieveMatchesForLedgerIds(array $ledgerIds)
	{
		$ledgerIds = array_values(array_unique(array_map('intval', $ledgerIds)));
		if (!$ledgerIds) {
			return [];
		}
		$placeholders = implode(',', array_fill(0, count($ledgerIds), '?'));
		$query = $this->pdo->prepare("
			select * from {$this->table} where ledger_id in ({$placeholders})
		");
		$query->execute($ledgerIds);
		$matches = [];
		foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$matches[$row['ledger_id']] = $this->convertRowToObject($row);
		}
		return $matches;
	}

	/**
	 * Set ->bankMatch on each ledger transaction object (null if unmatched).
	 *
	 * @param stdClass[] ...$transactionLists
	 */
	public function attachMatchesToLedgerTransactions(array ...$transactionLists)
	{
		$ids = [];
		foreach ($transactionLists as $list) {
			foreach ($list as $t) {
				$ids[] = $t->id;
			}
		}
		$matches = $this->retrieveMatchesForLedgerIds($ids);
		foreach ($transactionLists as $list) {
			foreach ($list as $t) {
				$t->bankMatch = $matches[$t->id] ?? null;
			}
		}
	}

	/**
	 * @param array $row
	 * @return stdClass
	 */
	public function convertRowToObject(array $row)
	{
		$t = (object)$row;
		$t->id = (int)$t->id;
		$t->amount = (float)$t->amount;
		$t->ledger_id = $t->ledger_id !== null ? (int)$t->ledger_id : null;
		$t->displayName = self::displayName($t->type, $t->memo);
		$t->formattedAmount = $t->amount < 0
			? '('. number_format(abs($t->amount), 2). ')'
			: number_format($t->amount, 2);
		$t->tshort = date('n/j', strtotime($t->posted_date));
		$t->tlong = date('n/j/y', strtotime($t->posted_date));
		$t->status = $t->ledger_id ? 'matched' : ($t->dismissed_at ? 'dismissed' : 'unreconciled');
		return $t;
	}

	/**
	 * A readable name from the bank's type and memo.  Card memos end in
	 * swipe date, reference and card numbers, which are noise for a person
	 * scanning the list.
	 *   "Check Card Purchase", "GOOGLE *Workspace cc@google.com CA Date 12/01/26 2469... 5817 Card 6742"
	 *     => "GOOGLE *Workspace cc@google.com CA"
	 *   "Online Transfer", "From Share 0035" => "Online Transfer: From Share 0035"
	 *
	 * @param string $type
	 * @param string $memo
	 * @return string
	 */
	public static function displayName($type, $memo)
	{
		$trimmed = trim(preg_replace('#\s+Date \d{2}/\d{2}/\d{2}\b.*$#', '', (string)$memo));
		if ($trimmed !== (string)$memo && $trimmed !== '') {
			return $trimmed; // a card purchase: the merchant says it all
		}
		if ($trimmed === '') {
			return (string)$type;
		}
		return $type ? "{$type}: {$trimmed}" : $trimmed;
	}
}
