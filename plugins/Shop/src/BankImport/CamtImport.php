<?php
declare(strict_types=1);

namespace Shop\BankImport;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * Parser for ISO 20022 camt.052 (account report), camt.053 (statement)
 * and camt.054 (debit / credit notification), any schema version.
 *
 * Only booked credits are returned. Reversals (RvslInd) are skipped.
 * Batch bookings (more than one transaction in an entry) are returned
 * as one entry with 'batch' => true, they cannot be assigned to an order.
 */
class CamtImport extends AbstractBankImport
{
	private const NS = 'c';

	/** Root element => element of a statement / report / notification */
	private const CONTAINERS = [
		'BkToCstmrStmt' => 'Stmt',          // camt.053
		'BkToCstmrAcctRpt' => 'Rpt',        // camt.052
		'BkToCstmrDbtCdtNtfctn' => 'Ntfctn', // camt.054
	];

	private DOMXPath $xpath;

	public function getName(): string
	{
		return 'camt';
	}

	public function parse(string $content): array
	{
		$this->xpath = $this->load($content);

		$doc = $this->xpath->document;
		$namespace = (string)$doc->documentElement->namespaceURI;
		$format = substr($namespace, (int)strrpos($namespace, ':') + 1);

		if (!str_starts_with($format, 'camt.05')) {
			throw new BankImportException('Not a camt file');
		}

		$statements = [];
		foreach (self::CONTAINERS as $root => $container) {
			foreach ($this->nodes($doc->documentElement, "$root/$container") as $node) {
				$statements[] = $node;
			}
		}

		if (count($statements) === 0) {
			throw new BankImportException('No statement found in camt file');
		}

		$account = null;
		$entries = [];

		foreach ($statements as $statement) {
			$iban = strtoupper($this->value($statement, 'Acct/Id/IBAN'));

			if ($iban !== '') {
				if ($account !== null && $account !== $iban) {
					throw new BankImportException('The file contains statements of more than one account');
				}
				$account = $iban;
			}

			foreach ($this->nodes($statement, 'Ntry') as $ntry) {
				$entry = $this->parseEntry($ntry);
				if ($entry !== null) {
					$entries[] = $entry;
				}
			}
		}

		return [
			'format' => $format,
			'account' => $account,
			'entries' => $entries,
		];
	}

	/**
	 * Returns null for entries which are not relevant (debits, not booked, reversals)
	 */
	private function parseEntry(DOMElement $ntry): ?array
	{
		if ($this->value($ntry, 'CdtDbtInd') !== 'CRDT') {
			return null;
		}

		if (strtolower($this->value($ntry, 'RvslInd')) === 'true') {
			return null;
		}

		// <Sts>BOOK</Sts> up to version 2013, <Sts><Cd>BOOK</Cd></Sts> since version 2019
		$status = $this->value($ntry, 'Sts/Cd') ?: $this->value($ntry, 'Sts');
		if ($status !== '' && $status !== 'BOOK') {
			return null;
		}

		$date = $this->value($ntry, 'BookgDt/Dt')
			?: $this->value($ntry, 'BookgDt/DtTm')
			?: $this->value($ntry, 'ValDt/Dt')
			?: $this->value($ntry, 'ValDt/DtTm');
		$date = substr($date, 0, 10);

		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
			throw new BankImportException('Entry without valid booking date');
		}

		$amountNode = $this->node($ntry, 'Amt');
		if ($amountNode === null) {
			throw new BankImportException('Entry without amount');
		}

		$transactions = $this->nodes($ntry, 'NtryDtls/TxDtls');
		$numberOfTx = (int)($this->value($ntry, 'NtryDtls/Btch/NbOfTxs') ?: count($transactions));
		$tx = $transactions[0] ?? null;

		// Remittance information: banks use different fields, so collect all of them
		$texts = [];
		if ($tx !== null) {
			$texts = array_merge(
				$this->values($tx, 'RmtInf/Ustrd'),
				$this->values($tx, 'RmtInf/Strd/CdtrRefInf/Ref'),
				$this->values($tx, 'AddtlTxInf')
			);
		}
		$texts = array_merge($texts, $this->values($ntry, 'AddtlNtryInf'));
		$texts = array_values(array_unique(array_filter(array_map([self::class, 'cleanText'], $texts))));

		$name = '';
		$iban = '';
		$reference = $this->value($ntry, 'AcctSvcrRef');

		if ($tx !== null) {
			// Up to version 2013 <Dbtr><Nm>, since version 2019 <Dbtr><Pty><Nm>
			$name = $this->value($tx, 'RltdPties/Dbtr/Nm')
				?: $this->value($tx, 'RltdPties/Dbtr/Pty/Nm')
				?: $this->value($tx, 'RltdPties/UltmtDbtr/Nm')
				?: $this->value($tx, 'RltdPties/UltmtDbtr/Pty/Nm');
			$iban = $this->value($tx, 'RltdPties/DbtrAcct/Id/IBAN');

			if ($reference === '') {
				$reference = $this->value($tx, 'Refs/AcctSvcrRef');
			}
			if ($reference === '') {
				$reference = $this->value($tx, 'Refs/EndToEndId');
				if ($reference === 'NOTPROVIDED') {
					$reference = '';
				}
			}
		}

		return [
			'booking_date' => $date,
			'amount' => self::normalizeAmount($amountNode->textContent),
			'currency' => strtoupper(trim($amountNode instanceof DOMElement ? $amountNode->getAttribute('Ccy') : '')),
			'name' => self::cleanText($name),
			'iban' => self::maskIban($iban),
			'text' => implode(' ', $texts),
			'reference' => self::cleanText($reference),
			'batch' => $numberOfTx > 1,
		];
	}

	private function load(string $content): DOMXPath
	{
		// Remove UTF-8 BOM
		if (str_starts_with($content, "\xEF\xBB\xBF")) {
			$content = substr($content, 3);
		}

		$doc = new DOMDocument();
		$previous = libxml_use_internal_errors(true);

		try {
			$ok = $doc->loadXML($content, LIBXML_NONET);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}

		if (!$ok || $doc->documentElement === null) {
			throw new BankImportException('The file is not a valid XML file');
		}

		// camt files never have a DTD, refuse them to avoid entity expansion
		if ($doc->doctype !== null) {
			throw new BankImportException('XML files with DOCTYPE are not supported');
		}

		$xpath = new DOMXPath($doc);
		$xpath->registerNamespace(self::NS, (string)$doc->documentElement->namespaceURI);

		return $xpath;
	}

	/**
	 * Converts a relative path like "Acct/Id/IBAN" to "c:Acct/c:Id/c:IBAN"
	 */
	private function path(string $path): string
	{
		return implode('/', array_map(fn($step) => self::NS . ':' . $step, explode('/', $path)));
	}

	/**
	 * @return DOMElement[]
	 */
	private function nodes(DOMNode $context, string $path): array
	{
		$list = $this->xpath->query($this->path($path), $context);

		return $list === false ? [] : iterator_to_array($list);
	}

	private function node(DOMNode $context, string $path): ?DOMNode
	{
		return $this->nodes($context, $path)[0] ?? null;
	}

	private function value(DOMNode $context, string $path): string
	{
		$node = $this->node($context, $path);

		return $node === null ? '' : trim($node->textContent);
	}

	/**
	 * @return string[]
	 */
	private function values(DOMNode $context, string $path): array
	{
		return array_map(fn($node) => trim($node->textContent), $this->nodes($context, $path));
	}
}
