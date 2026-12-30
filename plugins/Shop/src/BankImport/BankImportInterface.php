<?php
declare(strict_types=1);

namespace Shop\BankImport;

/**
 * Parser for bank statement files (camt, bank specific CSV, ...).
 *
 * parse() returns the statement in a format independent structure:
 *
 *   [
 *     'format'  => 'camt.053.001.08',   // detected format, for OrderPayments
 *     'account' => 'AT611904300234573201' or null, // IBAN of the statement account
 *     'entries' => [
 *       [
 *         'booking_date' => '2026-12-28',   // Y-m-d
 *         'amount'       => '120.00',       // string with 2 decimals, always positive
 *         'currency'     => 'EUR',
 *         'name'         => 'Max Muster',   // debtor, may be empty
 *         'iban'         => 'AT** **** **** **** 1234', // masked, may be empty
 *         'text'         => 'Invoice 2026-00042',       // remittance information, all fields joined
 *         'reference'    => '...',          // bank reference, may be empty (informational only)
 *         'batch'        => false,          // true if the entry is a batch booking (several transactions)
 *       ],
 *       ...
 *     ]
 *   ]
 *
 * Only credits (incoming payments) which are booked are returned.
 */
interface BankImportInterface
{
	/**
	 * @param string $content File content
	 * @throws BankImportException If the file cannot be parsed
	 */
	public function parse(string $content): array;

	/**
	 * Name of the format, e.g. for display
	 */
	public function getName(): string;
}
