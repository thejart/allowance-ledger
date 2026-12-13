<?php
/**
 * Import Delta Community CSV exports from the command line or cron.
 *
 *   php bin/import-bank-csv.php [--archive=DIR] FILE_OR_DIR...
 *
 * A directory imports every *.csv in it, so cron can watch a drop folder:
 *
 *   0 * * * * php /var/www/allowance-ledger/bin/import-bank-csv.php --archive=/srv/bank/done /srv/bank/inbox
 *
 * With --archive, each successfully imported file is moved there.
 * Re-importing a file (or overlapping exports) never creates duplicates.
 */
$root = dirname(__DIR__);
require $root. '/database.php';
require $root. '/bankCsvParser.php';
require $root. '/bankTransactionManager.php';

if (PHP_SAPI !== 'cli') {
	exit(1);
}

$archiveDir = null;
$paths = [];
foreach (array_slice($argv, 1) as $arg) {
	if (strpos($arg, '--archive=') === 0) {
		$archiveDir = rtrim(substr($arg, strlen('--archive=')), '/');
	} elseif ($arg === '-h' || $arg === '--help') {
		fwrite(STDOUT, "usage: php bin/import-bank-csv.php [--archive=DIR] FILE_OR_DIR...\n");
		exit(0);
	} else {
		$paths[] = $arg;
	}
}
if (!$paths) {
	fwrite(STDERR, "usage: php bin/import-bank-csv.php [--archive=DIR] FILE_OR_DIR...\n");
	exit(2);
}
if ($archiveDir !== null && !is_dir($archiveDir)) {
	fwrite(STDERR, "archive directory {$archiveDir} does not exist\n");
	exit(2);
}

$files = [];
foreach ($paths as $path) {
	if (is_dir($path)) {
		$files = array_merge($files, glob(rtrim($path, '/'). '/*.[cC][sS][vV]') ?: []);
	} elseif (is_file($path)) {
		$files[] = $path;
	} else {
		fwrite(STDERR, "no such file or directory: {$path}\n");
		exit(2);
	}
}

try {
	$env = Database::readEnv($root. '/.env');
} catch (RuntimeException $e) {
	fwrite(STDERR, $e->getMessage(). "\n");
	exit(1);
}
$manager = new BankTransactionManager(Database::connectWithEnv($env), $env['ledgerTable'], $env['bankTable']);
$parser = new BankCsvParser();

$failed = false;
foreach ($files as $file) {
	try {
		[$inserted, $skipped] = $manager->importTransactions($parser->parse(file_get_contents($file)));
		fwrite(STDOUT, basename($file). ": {$inserted} new, {$skipped} already imported"
			. ($parser->ignoredRows ? ", {$parser->ignoredRows} comment rows ignored" : ''). "\n");
		if ($archiveDir !== null) {
			rename($file, $archiveDir. '/'. date('Ymd-His'). '-'. basename($file));
		}
	} catch (Exception $e) {
		$failed = true;
		fwrite(STDERR, basename($file). ": ". $e->getMessage(). "\n");
	}
}
exit($failed ? 1 : 0);
