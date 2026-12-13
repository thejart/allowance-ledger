<?php

/**
 * The one place that knows how to read .env and open the database
 * connection, shared by the web app and the command-line scripts.
 *
 * .env is newline delimited:
 *   username
 *   password
 *   database
 *   ledger table
 *   bank transaction table (optional, defaults to bank_transaction)
 */
class Database
{
	const DEFAULT_BANK_TABLE = 'bank_transaction';

	/**
	 * @param string $envFile path to .env
	 * @return array{username: string, password: string, database: string, ledgerTable: string, bankTable: string}
	 * @throws RuntimeException when the file is missing or incomplete
	 */
	public static function readEnv($envFile)
	{
		$contents = is_readable($envFile) ? file_get_contents($envFile) : false;
		if ($contents === false) {
			throw new RuntimeException("Database settings not found: could not read {$envFile}");
		}
		$lines = array_map('trim', explode("\n", $contents));
		if (count($lines) < 4 || $lines[2] === '' || $lines[3] === '') {
			throw new RuntimeException("{$envFile} needs at least 4 lines: username, password, database, ledger table");
		}
		return [
			'username' => $lines[0],
			'password' => $lines[1],
			'database' => $lines[2],
			'ledgerTable' => $lines[3],
			'bankTable' => ($lines[4] ?? '') !== '' ? $lines[4] : self::DEFAULT_BANK_TABLE,
		];
	}

	/**
	 * @param string $username
	 * @param string $password
	 * @param string $database
	 * @return PDO
	 */
	public static function connect($username, $password, $database)
	{
		return new PDO("mysql:host=localhost;dbname=". $database, $username, $password, [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
		]);
	}

	/**
	 * @param array $env from readEnv()
	 * @return PDO
	 */
	public static function connectWithEnv(array $env)
	{
		return self::connect($env['username'], $env['password'], $env['database']);
	}
}
