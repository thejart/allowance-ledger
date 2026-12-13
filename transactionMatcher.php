<?php

/**
 * Scores how likely a ledger entry is the same purchase as a posted bank
 * transaction, and turns those scores into match suggestions.
 *
 * Pure logic, no database: callers hand in plain arrays.
 *
 *   bank:   ['id', 'amount' (signed, negative = debit), 'posted_date',
 *            'purchase_date' (nullable), 'memo', 'type']
 *   ledger: ['id', 'amount' (always positive), 'credit', 'time', 'description']
 *
 * A score runs 0-100:
 *   amount       60  exact; partial credit down to 25% off (tips, holds)
 *   date         30  ledger entry on the purchase date, tapering off
 *                    the later (or earlier) it was entered
 *   description  10  words from the ledger description found in the memo
 */
class TransactionMatcher
{
	const MAX_AMOUNT_VARIANCE = 0.25;
	const STRONG_SCORE = 80;
	const STRONG_MARGIN = 15;
	const SUGGESTIONS_PER_ROW = 3;
	const POSTING_DELAY_DAYS = 5;  // a purchase posts within this many days
	const MAX_DAYS_LATE = 30;      // ledger entry made this long after the purchase
	const MAX_DAYS_EARLY = 30;     // ...or this long before it

	/**
	 * @param array $bank
	 * @param array $ledger
	 * @return float|null null when the two cannot be the same transaction
	 */
	public function score(array $bank, array $ledger)
	{
		$bankIsCredit = $bank['amount'] > 0;
		if ($bankIsCredit !== (bool)$ledger['credit']) {
			return null;
		}

		$amountScore = $this->scoreAmount(abs((float)$bank['amount']), abs((float)$ledger['amount']));
		if ($amountScore === null) {
			return null;
		}
		$dateScore = $this->scoreDate($bank, $ledger);
		if ($dateScore === null) {
			return null;
		}
		$descriptionScore = $this->scoreDescription($ledger['description'] ?? '', ($bank['memo'] ?? ''). ' '. ($bank['type'] ?? ''));

		return round($amountScore + $dateScore + $descriptionScore, 1);
	}

	/**
	 * @param float $bankAmount positive
	 * @param float $ledgerAmount positive
	 * @return float|null
	 */
	protected function scoreAmount($bankAmount, $ledgerAmount)
	{
		$difference = abs($bankAmount - $ledgerAmount);
		if ($difference < 0.005) {
			return 60.0;
		}
		if ($bankAmount <= 0) {
			return null;
		}
		$variance = $difference / $bankAmount;
		if ($variance > self::MAX_AMOUNT_VARIANCE) {
			return null;
		}
		// Close-but-not-exact amounts get at most 40, so they never outrank
		// an exact amount with a plausible date.
		return 40.0 * (1 - $variance / self::MAX_AMOUNT_VARIANCE);
	}

	/**
	 * How plausible the ledger entry's date is.  Ledger entries are often
	 * made the day of the purchase, but not always: they can trail it by
	 * days or weeks, so lateness lowers the score gradually instead of
	 * ruling a match out.
	 *
	 * Card purchases carry the swipe date, which pins down when the
	 * purchase happened.  Everything else only has the posting date, and
	 * the purchase happened somewhere in the few days before it.
	 *
	 * @param array $bank
	 * @param array $ledger
	 * @return float|null
	 */
	protected function scoreDate(array $bank, array $ledger)
	{
		$ledgerDate = new DateTime(date('Y-m-d', strtotime($ledger['time'])));
		if ($bank['purchase_date']) {
			$earliest = $latest = new DateTime($bank['purchase_date']);
		} else {
			$latest = new DateTime($bank['posted_date']);
			$earliest = (clone $latest)->modify('-'. self::POSTING_DELAY_DAYS. ' days');
		}

		if ($ledgerDate > $latest) {
			return $this->scoreLateness((int)$latest->diff($ledgerDate)->format('%a'));
		}
		if ($ledgerDate < $earliest) {
			// entered before the purchase happened: a pre-entered bill, or a
			// check that took a while to be cashed
			$early = (int)$ledgerDate->diff($earliest)->format('%a');
			if ($early > self::MAX_DAYS_EARLY) {
				return null;
			}
			return $early <= 1 ? 20.0 : ($early <= 7 ? 10.0 : 3.0);
		}
		return 30.0;
	}

	/**
	 * @param int $days how many days after the purchase the ledger entry was made
	 * @return float|null
	 */
	protected function scoreLateness($days)
	{
		if ($days > self::MAX_DAYS_LATE) {
			return null;
		}
		if ($days <= 1) {
			return 28.0;
		}
		if ($days <= 3) {
			return 24.0;
		}
		if ($days <= 7) {
			return 18.0;
		}
		if ($days <= 14) {
			return 10.0;
		}
		return 4.0;
	}

	/**
	 * @param string $ledgerDescription eg. "google workspace"
	 * @param string $bankText eg. "GOOGLE *Workspace_ever cc@google.com CA ..."
	 * @return float
	 */
	protected function scoreDescription($ledgerDescription, $bankText)
	{
		$words = $this->words($ledgerDescription);
		if (!$words) {
			return 0.0;
		}
		$haystack = strtolower($bankText);
		$found = 0;
		foreach ($words as $word) {
			if (strpos($haystack, $word) !== false) {
				$found++;
			}
		}
		return 10.0 * $found / count($words);
	}

	/**
	 * @param string $text
	 * @return string[] lowercase words of 3+ letters/digits
	 */
	protected function words($text)
	{
		preg_match_all('/[a-z0-9]{3,}/', strtolower($text), $m);
		return array_values(array_unique($m[0]));
	}

	/**
	 * Suggest ledger entries for each bank transaction.
	 *
	 * The top suggestions are assigned greedily across all rows, best score
	 * first, so the same ledger entry is never anyone's top pick twice: if
	 * two $5 coffees posted, each gets a different $5 ledger entry.
	 *
	 * @param array[] $bankTransactions
	 * @param array[] $ledgerTransactions unmatched ledger entries
	 * @return array[] keyed by bank id: [
	 *   'best' => ['ledger' => array, 'score' => float]|null,
	 *   'alternatives' => [['ledger' => array, 'score' => float], ...],
	 *   'strong' => bool,  true when 'best' is a confident, unambiguous match
	 * ]
	 */
	public function suggest(array $bankTransactions, array $ledgerTransactions)
	{
		$candidates = [];
		$pairs = [];
		foreach ($bankTransactions as $bank) {
			$candidates[$bank['id']] = [];
			foreach ($ledgerTransactions as $ledger) {
				$score = $this->score($bank, $ledger);
				if ($score !== null) {
					$candidates[$bank['id']][] = ['ledger' => $ledger, 'score' => $score];
					$pairs[] = [$bank['id'], $ledger['id'], $score];
				}
			}
			usort($candidates[$bank['id']], fn($a, $b) => $b['score'] <=> $a['score']);
		}

		// Greedy global assignment of each row's best pick
		usort($pairs, fn($a, $b) => $b[2] <=> $a[2]);
		$bestLedgerId = [];
		$takenLedgerIds = [];
		foreach ($pairs as [$bankId, $ledgerId, $score]) {
			if (isset($bestLedgerId[$bankId]) || isset($takenLedgerIds[$ledgerId])) {
				continue;
			}
			$bestLedgerId[$bankId] = $ledgerId;
			$takenLedgerIds[$ledgerId] = true;
		}

		$suggestions = [];
		foreach ($candidates as $bankId => $rowCandidates) {
			$best = null;
			$alternatives = [];
			foreach ($rowCandidates as $candidate) {
				if (isset($bestLedgerId[$bankId]) && $candidate['ledger']['id'] == $bestLedgerId[$bankId]) {
					$best = $candidate;
				} else {
					$alternatives[] = $candidate;
				}
			}
			$alternatives = array_slice($alternatives, 0, self::SUGGESTIONS_PER_ROW - ($best ? 1 : 0));
			$suggestions[$bankId] = [
				'best' => $best,
				'alternatives' => $alternatives,
				'strong' => $this->isStrong($best, $rowCandidates),
			];
		}
		return $suggestions;
	}

	/**
	 * Strong means a high score with no close competitor for this row.
	 *
	 * @param array|null $best
	 * @param array[] $rowCandidates sorted best first
	 * @return bool
	 */
	protected function isStrong($best, array $rowCandidates)
	{
		if (!$best || $best['score'] < self::STRONG_SCORE) {
			return false;
		}
		foreach ($rowCandidates as $candidate) {
			if ($candidate['ledger']['id'] != $best['ledger']['id']
					&& $best['score'] - $candidate['score'] < self::STRONG_MARGIN) {
				return false;
			}
		}
		return true;
	}
}
