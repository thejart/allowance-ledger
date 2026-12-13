<?php

/**
 * Parses the transaction CSV that Delta Community Credit Union's online
 * banking exports.  The file starts with a few lines of account metadata,
 * followed by a header row and one row per posted transaction:
 *
 *   Transaction Number,Date,Description,Memo,Amount Debit,Amount Credit,Balance,Check Number
 *
 * Each row is normalized into an associative array ready for
 * BankTransactionManager::importTransactions().
 */
class BankCsvParser
{
	const HEADER_FIRST_COLUMN = 'Transaction Number';
	const UID_NAMESPACE = 'dccu-checking';

	/** @var int rows in the last parse() that moved no money, eg. "Comment" rows */
	public $ignoredRows = 0;

	/**
	 * @param string $contents raw CSV file contents
	 * @return array[] normalized transactions, in file order; rows that move
	 *                 no money are left out and counted in $ignoredRows
	 * @throws InvalidArgumentException when no header row is found
	 */
	public function parse($contents)
	{
		$contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents); // strip a UTF-8 BOM
		$stream = fopen('php://temp', 'r+');
		fwrite($stream, $contents);
		rewind($stream);

		$header = null;
		$rows = [];
		while (($fields = fgetcsv($stream, null, ',', '"', '')) !== false) {
			if ($header === null) {
				// Skip the metadata lines until we reach the header row
				if (isset($fields[0]) && trim($fields[0]) === self::HEADER_FIRST_COLUMN) {
					$header = array_map('trim', $fields);
				}
				continue;
			}
			if (count(array_filter($fields, fn($f) => trim((string)$f) !== '')) === 0) {
				continue; // blank line
			}
			$row = [];
			foreach ($header as $i => $column) {
				$row[$column] = isset($fields[$i]) ? trim($fields[$i]) : '';
			}
			$rows[] = $row;
		}
		fclose($stream);

		if ($header === null) {
			throw new InvalidArgumentException("No '". self::HEADER_FIRST_COLUMN. "' header row found; is this a Delta Community transaction export?");
		}

		return $this->normalizeRows($rows);
	}

	/**
	 * @param array[] $rows keyed by CSV header name
	 * @return array[]
	 */
	protected function normalizeRows(array $rows)
	{
		$transactions = array_values(array_filter(array_map([$this, 'normalizeRow'], $rows)));
		$this->ignoredRows = count($rows) - count($transactions);

		// The bank's transaction number is built from the posting date,
		// amount and type, so two identical purchases on the same day (two
		// $5 coffees) share one.  Number repeats by occurrence, oldest
		// first, so each gets its own uid and a later export that adds a
		// third coffee to the same day doesn't renumber the first two.
		// That keeps re-imports of overlapping exports idempotent.
		$chronological = array_keys($transactions);
		if ($this->isNewestFirst($transactions)) {
			$chronological = array_reverse($chronological);
		}
		$occurrences = [];
		foreach ($chronological as $i) {
			$key = $transactions[$i]['bank_txn_number']. '|'. $transactions[$i]['memo'];
			$occurrences[$key] = ($occurrences[$key] ?? 0) + 1;
			$transactions[$i]['uid'] = $this->buildUid($transactions[$i], $occurrences[$key]);
		}
		return $transactions;
	}

	/**
	 * Delta exports newest first.  Only an export whose dates clearly run
	 * the other way is treated as oldest first.
	 *
	 * @param array[] $transactions
	 * @return bool
	 */
	protected function isNewestFirst(array $transactions)
	{
		if (count($transactions) < 2) {
			return true;
		}
		$first = $transactions[0]['posted_date'];
		$last = $transactions[count($transactions) - 1]['posted_date'];
		return $first >= $last;
	}

	/**
	 * @param array $row keyed by CSV header name
	 * @return array|null null for a row that moves no money
	 */
	protected function normalizeRow(array $row)
	{
		$txnNumber = $row['Transaction Number'] ?? '';
		$date = $row['Date'] ?? '';
		$debit = $this->parseMoney($row['Amount Debit'] ?? '');
		$credit = $this->parseMoney($row['Amount Credit'] ?? '');

		if ($txnNumber === '') {
			throw new InvalidArgumentException('Row is missing a Transaction Number');
		}
		// The export includes rows that aren't transactions, like
		// "...*0.00*542**Comment", with no amount (or 0.00) on either side.
		if (!$debit && !$credit) {
			return null;
		}
		$postedDate = DateTime::createFromFormat('!m/d/Y', $date);
		if (!$postedDate) {
			throw new InvalidArgumentException("Unrecognized date '{$date}' for transaction {$txnNumber}");
		}

		// Debits are exported as negative numbers already; be defensive in
		// case that ever changes.
		$amount = $debit ? -abs($debit) : abs($credit);
		$memo = $row['Memo'] ?? '';

		return [
			'bank_txn_number' => $txnNumber,
			'posted_date' => $postedDate->format('Y-m-d'),
			'purchase_date' => $this->extractPurchaseDate($memo),
			'amount' => round($amount, 2),
			'type' => $row['Description'] ?? '',
			'memo' => $memo,
			'balance' => $this->parseMoney($row['Balance'] ?? ''),
			'check_number' => ($row['Check Number'] ?? '') !== '' ? $row['Check Number'] : null,
		];
	}

	/**
	 * Card purchases carry the date the card was swiped in the memo, which
	 * can be days before the posting date, eg:
	 *   "GOOGLE *Workspace cc@google.com CA Date 12/01/26 2469... 5817 Card 6742"
	 *
	 * @param string $memo
	 * @return string|null Y-m-d
	 */
	public function extractPurchaseDate($memo)
	{
		if (preg_match('#\bDate (\d{2}/\d{2}/\d{2})\b#', $memo, $m)) {
			$date = DateTime::createFromFormat('!m/d/y', $m[1]);
			if ($date) {
				return $date->format('Y-m-d');
			}
		}
		return null;
	}

	/**
	 * @param string $value eg. "-1,287.02", "$16.80", ""
	 * @return float|null
	 */
	protected function parseMoney($value)
	{
		$value = str_replace(['$', ',', ' '], '', (string)$value);
		if ($value === '') {
			return null;
		}
		if (!is_numeric($value)) {
			throw new InvalidArgumentException("Unrecognized amount '{$value}'");
		}
		return (float)$value;
	}

	/**
	 * @param array $transaction
	 * @param int $occurrence 1 for the first row with this number and memo, 2 for the next...
	 * @return string
	 */
	protected function buildUid(array $transaction, $occurrence)
	{
		return hash('sha256', implode('|', [
			self::UID_NAMESPACE,
			$transaction['bank_txn_number'],
			$transaction['memo'],
			$occurrence,
		]));
	}
}
