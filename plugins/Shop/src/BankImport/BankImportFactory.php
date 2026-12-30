<?php
declare(strict_types=1);

namespace Shop\BankImport;

use Cake\Core\Configure;

/**
 * Creates the bank statement parser configured in app_local.php:
 *
 *   'Shop' => [
 *       'BankImport' => 'camt',             // camt.052 / camt.053 / camt.054
 *       // or
 *       'BankImport' => 'csv.ErsteGeorge',  // class Shop\BankImport\Csv\ErsteGeorge
 *   ]
 *
 * Without configuration the bank import is not available.
 */
class BankImportFactory
{
	public const CONFIG_KEY = 'Shop.BankImport';

	public static function isEnabled(): bool
	{
		return !empty(Configure::read(self::CONFIG_KEY));
	}

	/**
	 * @throws BankImportException If not configured or the format is unknown
	 */
	public static function create(?string $format = null): BankImportInterface
	{
		$format = $format ?? (string)Configure::read(self::CONFIG_KEY);

		if ($format === '') {
			throw new BankImportException('Bank import is not configured');
		}

		if ($format === 'camt') {
			return new CamtImport();
		}

		if (str_starts_with($format, 'csv.')) {
			$name = substr($format, 4);
			$class = __NAMESPACE__ . '\\Csv\\' . $name;

			if (preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $name) && class_exists($class)
					&& is_subclass_of($class, BankImportInterface::class)) {
				return new $class();
			}
		}

		throw new BankImportException('Unknown bank import format: ' . $format);
	}
}
