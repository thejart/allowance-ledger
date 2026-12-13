<?php
$startTime = microtime(true);
require 'database.php';
require 'ledgerManager.php';
require 'bankCsvParser.php';
require 'bankTransactionManager.php';
require 'transactionMatcher.php';
require 'verb.php';
// Credit to https://github.com/adamtomecek/Template
require 'templateManager/Template.php';

$pathArray = pathinfo(__FILE__);
// $path should be used to point to the root web directory for this app, if it's not /
$path = "allowance-ledger/";
$thisScript = $pathArray['basename'];
$host = $_SERVER['HTTP_HOST'];
try {
	$env = Database::readEnv(__DIR__. '/.env');
} catch (RuntimeException $e) {
	error_log($e->getMessage(). ', exiting');
	exit(1);
}
$pdo = Database::connectWithEnv($env);
$ledgerManager = new LedgerManager($env['username'], $env['password'], $env['database'], $env['ledgerTable'], $pdo);
$bankManager = new BankTransactionManager($pdo, $env['ledgerTable'], $env['bankTable']);

$verb = getRequestParam('verb', Verb::TRANSACTIONS);
$id = (int)getRequestParam('id');
$description = getRequestParam('description');
$amount = getRequestParam('amount');
$credit = getRequestParam('credit');
$cleared = getRequestParam('cleared', 0);
$searchQuery = trim((string)getRequestParam('q'));
$duration = getRequestParam('duration', 30);
$windowStartDate = date('Y-m-d', strtotime("-". $duration. " days"));

if (isset($verb)) {
	if ($verb == Verb::UPDATE &&
			$ledgerManager->validateUpdate($id, $description, $amount, $cleared)) {
		$ledgerManager->updateTransaction($id, $description, $amount, $cleared);
		error_log('updated transaction: '. $id);
		redirectTo("{$host}/{$path}{$thisScript}");
	}
	elseif ($verb == Verb::CREATE && $ledgerManager->validateCreate($description, $amount, $credit)) {
		$ledgerManager->insertTransaction($description, $amount, $credit);
		error_log('inserted transaction');
		redirectTo("{$host}/{$path}{$thisScript}");
	}
	elseif ($verb == Verb::DELETE && $ledgerManager->validateDelete($id)) {
		$ledgerManager->deleteTransaction($id);
		error_log('deleted transaction: '. $id);
		redirectTo("{$host}/{$path}{$thisScript}");
	}
	elseif ($verb == Verb::TRANSACTIONS) {
		$template = new Template();
		$template->thisScript = $thisScript;
		$template->totalBalance = $ledgerManager->getBalance();
		$template->daysLeft = $ledgerManager->numberOfDaysLeftInPayPeriod();
		$template->unclearedAmount = number_format($ledgerManager->getUnclearedAmount(), 2);
		$transactions = $ledgerManager->retrieveARangeOfTransactions($windowStartDate);
		$unclearedTransactions = $ledgerManager->getAllUnclearedTransactionsBeforeCutoffDate($windowStartDate);
		$bankManager->attachMatchesToLedgerTransactions($transactions, $unclearedTransactions);
		$template->transactions = $transactions;
		$template->unclearedTransactions = $unclearedTransactions;
		$template->budgetLiClass = 'active';
		$template->summaryLiClass = '';
		$template->reconcileLiClass = '';
		$template->unreconciledCount = $bankManager->countUnreconciled();
		$template->verbSearch = Verb::SEARCH;
		$template->searchQuery = '';
		$template->nextWindowEnd = $windowStartDate;
		$template->verbMoreTransactions = Verb::MORE_TRANSACTIONS;
		$template->verbCreate = Verb::CREATE;
		$template->setFile('templates/bs-table-transactions.phtml')
			->setLayout('templates/@bs-layout.phtml')
			->render();
	}
	elseif ($verb == Verb::MORE_TRANSACTIONS) {
		$windowEndDate = date('Y-m-d', strtotime(getRequestParam('windowEndDate')));
		$unixEndDate = strtotime($windowEndDate);
		$windowStartDate = date('Y-m-d', strtotime("-". $duration. " days", $unixEndDate));
		$template = new Template();
		$template->thisScript = $thisScript;
		$template->windowEndDate = $windowEndDate;
		$template->windowStartDate = $windowStartDate;
		$transactions = $ledgerManager->retrieveARangeOfTransactions($windowStartDate, $windowEndDate);
		$unclearedTransactions = $ledgerManager->getAllUnclearedTransactionsBeforeCutoffDate($windowStartDate);
		$bankManager->attachMatchesToLedgerTransactions($transactions, $unclearedTransactions);
		$template->transactions = $transactions;
		$template->unclearedTransactions = $unclearedTransactions;
		$template->nextWindowEnd = $windowStartDate;
		$template->verbMoreTransactions = Verb::MORE_TRANSACTIONS;
		$template->setFile('templates/more-transactions.phtml')
			->setLayout('templates/@null-layout.phtml')
			->render();
	}
	elseif ($verb == Verb::SUMMARY) {
		list($durationDescriptions, $transactionGroups) = setupSummary($duration, $ledgerManager);
		$template = new Template();
		$template->thisScript = $thisScript;
		$template->totalBalance = $ledgerManager->getBalance();
		$template->daysLeft = $ledgerManager->numberOfDaysLeftInPayPeriod();
		$template->duration = $duration;
		$template->durationDescriptions = $durationDescriptions;
		$template->transactionGroups = $transactionGroups;
		$template->nextOffsetDays = $duration * LedgerManager::SUMMARY_PAGE_SIZE;
		$template->budgetLiClass = '';
		$template->summaryLiClass = 'active';
		$template->reconcileLiClass = '';
		$template->unreconciledCount = $bankManager->countUnreconciled();
		$template->verbSearch = Verb::SEARCH;
		$template->searchQuery = '';
		$template->verbMoreSummary = Verb::MORE_SUMMARY;
		$template->verbCreate = Verb::CREATE;
		$template->setFile('templates/bs-table-summary.phtml')
			->setLayout('templates/@bs-layout.phtml')
			->render();
	}
	elseif ($verb == Verb::MORE_SUMMARY) {
		$offsetDays = (int)getRequestParam('offsetDays', 0);
		$transactionGroups = $ledgerManager->retrieveChunksOfGroupedTransactions($duration, LedgerManager::SUMMARY_PAGE_SIZE, $offsetDays);
		$hasMoreData = (bool)array_filter($transactionGroups, function($g) {
			return !empty($g->transactions);
		});
		$template = new Template();
		$template->thisScript = $thisScript;
		$template->duration = $duration;
		$template->transactionGroups = $transactionGroups;
		$template->hasMoreData = $hasMoreData;
		$template->nextOffsetDays = $offsetDays + $duration * LedgerManager::SUMMARY_PAGE_SIZE;
		$template->verbMoreSummary = Verb::MORE_SUMMARY;
		$template->setFile('templates/more-summary.phtml')
			->setLayout('templates/@null-layout.phtml')
			->render();
	}
	elseif ($verb == Verb::SEARCH) {
		$transactions = $searchQuery ? $ledgerManager->searchTransactionsByDescription($searchQuery) : [];
		$matchCount = $searchQuery ? $ledgerManager->countTransactionsMatchingDescription($searchQuery) : 0;
		$template = new Template();
		$template->thisScript = $thisScript;
		$template->totalBalance = $ledgerManager->getBalance();
		$template->daysLeft = $ledgerManager->numberOfDaysLeftInPayPeriod();
		$template->transactions = $transactions;
		$template->matchCount = $matchCount;
		$template->hasQuery = (bool)$searchQuery;
		$template->hasMoreData = count($transactions) < $matchCount;
		$template->nextOffset = count($transactions);
		$template->budgetLiClass = '';
		$template->summaryLiClass = '';
		$template->reconcileLiClass = '';
		$template->unreconciledCount = $bankManager->countUnreconciled();
		$template->verbSearch = Verb::SEARCH;
		$template->verbMoreSearch = Verb::MORE_SEARCH;
		$template->searchQuery = htmlspecialchars($searchQuery, ENT_QUOTES);
		$template->verbCreate = Verb::CREATE;
		$template->setFile('templates/bs-table-search.phtml')
			->setLayout('templates/@bs-layout.phtml')
			->render();
	}
	elseif ($verb == Verb::MORE_SEARCH) {
		$offset = (int)getRequestParam('offset', 0);
		$transactions = $searchQuery
			? $ledgerManager->searchTransactionsByDescription($searchQuery, LedgerManager::SEARCH_PAGE_SIZE, $offset)
			: [];
		$matchCount = $searchQuery ? $ledgerManager->countTransactionsMatchingDescription($searchQuery) : 0;
		$template = new Template();
		$template->thisScript = $thisScript;
		$template->transactions = $transactions;
		$template->hasMoreData = ($offset + count($transactions)) < $matchCount;
		$template->nextOffset = $offset + count($transactions);
		$template->verbMoreSearch = Verb::MORE_SEARCH;
		$template->searchQuery = htmlspecialchars($searchQuery, ENT_QUOTES);
		$template->setFile('templates/more-search.phtml')
			->setLayout('templates/@null-layout.phtml')
			->render();
	}
	elseif ($verb == Verb::UPDATE_MODAL) {
		$transaction = $ledgerManager->retrieveTransaction($id);
		$template = new Template();
		$template->thisScript = $thisScript;
		$template->id = $transaction->id;
		$template->description = $transaction->description;
		$template->amount = $transaction->amount;
		$template->cleared = $transaction->cleared;
		$bankManager->attachMatchesToLedgerTransactions([$transaction]);
		$template->bankMatch = $transaction->bankMatch;
		$template->time = date('M j, Y g:i A', strtotime($transaction->time));
		$template->verbUpdate = Verb::UPDATE;
		$template->verbDelete = Verb::DELETE;
		$template->setFile('templates/update-modal.phtml')
			->setLayout('templates/@null-layout.phtml')
			->render();
	}
	elseif ($verb == Verb::RECONCILE) {
		$template = new Template();
		$template->thisScript = $thisScript;
		$template->totalBalance = $ledgerManager->getBalance();
		$template->daysLeft = $ledgerManager->numberOfDaysLeftInPayPeriod();
		$template->budgetLiClass = '';
		$template->summaryLiClass = '';
		$template->reconcileLiClass = 'active';
		$template->verbSearch = Verb::SEARCH;
		$template->searchQuery = '';
		$template->verbCreate = Verb::CREATE;
		$template->verbImport = Verb::BANK_IMPORT;
		$template->verbs = [
			'match' => Verb::BANK_MATCH,
			'unmatch' => Verb::BANK_UNMATCH,
			'dismiss' => Verb::BANK_DISMISS,
			'undismiss' => Verb::BANK_UNDISMISS,
			'candidates' => Verb::BANK_CANDIDATES,
		];
		$unreconciled = $bankManager->retrieveUnreconciled();
		attachSuggestions($unreconciled, $bankManager, new TransactionMatcher());
		$template->unreconciled = $unreconciled;
		$template->unreconciledCount = count($unreconciled);
		$template->strongCount = count(array_filter($unreconciled, fn($b) => $b->strong));
		$template->recent = $bankManager->retrieveRecentlyReconciled();
		$template->flash = buildImportFlash();
		$template->setFile('templates/bs-reconcile.phtml')
			->setLayout('templates/@bs-layout.phtml')
			->render();
	}
	elseif ($verb == Verb::BANK_IMPORT) {
		$query = [];
		try {
			$upload = $_FILES['csv'] ?? null;
			if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
				throw new InvalidArgumentException('No file was uploaded');
			}
			$parser = new BankCsvParser();
			list($inserted, $skipped) = $bankManager->importTransactions($parser->parse(file_get_contents($upload['tmp_name'])));
			$query = ['imported' => $inserted, 'skipped' => $skipped, 'ignored' => $parser->ignoredRows];
			error_log("imported bank csv: {$inserted} new, {$skipped} skipped, {$parser->ignoredRows} non-transaction rows ignored");
		} catch (Exception $e) {
			$query = ['importError' => $e->getMessage()];
			error_log('bank csv import failed: '. $e->getMessage());
		}
		redirectTo("{$host}/{$path}{$thisScript}?verb=". Verb::RECONCILE. '&'. http_build_query($query));
	}
	elseif (in_array($verb, [Verb::BANK_MATCH, Verb::BANK_UNMATCH, Verb::BANK_DISMISS, Verb::BANK_UNDISMISS])) {
		$ok = false;
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			http_response_code(405);
			header('Content-Type: application/json');
			echo json_encode(['ok' => false, 'error' => 'POST only']);
			exit(0);
		}
		if ($id) {
			if ($verb == Verb::BANK_MATCH) {
				$ok = $bankManager->match($id, (int)getRequestParam('ledgerId'));
			} elseif ($verb == Verb::BANK_UNMATCH) {
				$ok = $bankManager->unmatch($id);
			} elseif ($verb == Verb::BANK_DISMISS) {
				$ok = $bankManager->dismiss($id);
			} else {
				$ok = $bankManager->undismiss($id);
			}
		}
		header('Content-Type: application/json');
		echo json_encode([
			'ok' => $ok,
			'error' => $ok ? null : 'That transaction changed since the page loaded; reload to see its current state.',
		]);
	}
	elseif ($verb == Verb::BANK_CANDIDATES) {
		$bank = $bankManager->retrieveBankTransaction($id);
		$candidates = $bank ? $bankManager->searchLedgerCandidates($bank, $searchQuery) : [];
		$template = new Template();
		$template->candidates = array_map('formatLedgerCandidate', $candidates, array_fill(0, count($candidates), $bank));
		$template->searchQuery = $searchQuery;
		$template->setFile('templates/bank-candidates.phtml')
			->setLayout('templates/@null-layout.phtml')
			->render();
	}
	else {
		echo '(nope)';
	}
}
$logString = "[jart] verb: ". $verb. " duration: ". $duration. " in secs: ". (microtime(true)-$startTime);
error_log($logString);

function getRequestParam($field, $default = null) {
	return isset($_REQUEST[$field]) ? $_REQUEST[$field] : $default;
}
function redirectTo($URL) {
	header( "HTTP/1.1 301 Moved Permanently" );
	header( "Status: 301 Moved Permanently" );
	header( "Location: https://{$URL}");
	exit(0); // This is Optional but suggested, to avoid any accidental output
}
function setupSummary($duration, $ledgerManager, $offsetDays = 0) {
	$durationDescriptions = [
		'Weekly' => 7,
		'Bi-Weekly' => 15,
		'Monthly' => 30,
		'Quarterly' => 91,
		'Bi-Annually' => 183
	];
	$transactionGroups = $ledgerManager->retrieveChunksOfGroupedTransactions($duration, LedgerManager::SUMMARY_PAGE_SIZE, $offsetDays);
	return [$durationDescriptions, $transactionGroups];
}

/**
 * Escape a value for HTML output (bank memos come from outside this app).
 */
function h($value) {
	return htmlspecialchars((string)$value, ENT_QUOTES);
}

/**
 * Give each unreconciled bank transaction ->suggestions (best first) and
 * ->strong, drawing from ledger entries not yet matched to anything.
 */
function attachSuggestions(array $bankTransactions, BankTransactionManager $bankManager, TransactionMatcher $matcher) {
	foreach ($bankTransactions as $b) {
		$b->suggestions = [];
		$b->strong = false;
	}
	if (!$bankTransactions) {
		return;
	}
	$dates = array_map(fn($b) => $b->purchase_date ?: $b->posted_date, $bankTransactions);
	// the widest window TransactionMatcher::scoreDate() will accept
	$pool = $bankManager->retrieveUnmatchedLedgerEntries(
		date('Y-m-d', strtotime(min($dates). ' -'. (TransactionMatcher::MAX_DAYS_EARLY + TransactionMatcher::POSTING_DELAY_DAYS). ' days')),
		date('Y-m-d', strtotime(max($dates). ' +'. TransactionMatcher::MAX_DAYS_LATE. ' days'))
	);
	$suggestions = $matcher->suggest(array_map(fn($b) => (array)$b, $bankTransactions), $pool);
	foreach ($bankTransactions as $b) {
		$s = $suggestions[$b->id];
		if ($s['best']) {
			$b->suggestions[] = formatLedgerCandidate($s['best']['ledger'], $b, $s['best']['score'], true);
		}
		foreach ($s['alternatives'] as $alternative) {
			$b->suggestions[] = formatLedgerCandidate($alternative['ledger'], $b, $alternative['score'], false);
		}
		$b->strong = $s['strong'];
	}
}

/**
 * A ledger row shaped for display next to a bank transaction.
 */
function formatLedgerCandidate(array $ledger, $bank, $score = null, $isBest = false) {
	$c = new stdClass();
	$c->id = (int)$ledger['id'];
	$c->description = $ledger['description'];
	$c->amount = (float)$ledger['amount'];
	$c->formattedAmount = $ledger['credit'] ? number_format($ledger['amount'], 2) : '('. number_format($ledger['amount'], 2). ')';
	$c->tshort = date('n/j', strtotime($ledger['time']));
	$c->score = $score;
	$c->isBest = $isBest;
	$c->amountDiffers = $bank && abs(abs($bank->amount) - $c->amount) >= 0.005;
	return $c;
}

/**
 * The result of the last import, from the redirect's query string.
 */
function buildImportFlash() {
	if (isset($_GET['importError'])) {
		return ['class' => 'alert-danger', 'message' => 'Import failed: '. $_GET['importError']];
	}
	if (isset($_GET['imported'])) {
		$inserted = (int)$_GET['imported'];
		$skipped = (int)($_GET['skipped'] ?? 0);
		$message = $inserted. ' new transaction'. ($inserted == 1 ? '' : 's'). ' imported';
		if ($skipped) {
			$message .= ", {$skipped} already imported";
		}
		$ignored = (int)($_GET['ignored'] ?? 0);
		if ($ignored) {
			$message .= ", {$ignored} comment row". ($ignored == 1 ? '' : 's'). ' ignored';
		}
		return ['class' => 'alert-success', 'message' => $message];
	}
	return null;
}
