<?php
	// Result of the bank import, tab separated, see layout/csv/default.php for encoding.
	// Dates are ISO (Y-m-d), amounts with decimal point, strings without quotes.
	
	// Text from the bank file is entered by the payer: remove tabs and line breaks,
	// which would break the format, and prevent formula injection in Excel / LibreOffice
	$text = function($value) {
		$value = trim(preg_replace('/[\t\r\n]+/u', ' ', (string) $value) ?? '');
		
		if ($value !== '' && strpos('=+-@', $value[0]) !== false)
			$value = "'" . $value;
		
		return $value;
	};
	
	$headers = array(
		'Booking Date',
		'Amount',
		'Currency',
		'Name',
		'IBAN',
		'Text',
		'Invoice',
		'Order ID',
		'Outstanding',
		'Status Before',
		'Status After',
		'Result',
		'Reason'
	);
	
	echo implode("\t", $headers);
	echo "\n";
	
	foreach ($rows as $row) {
		$columns = array(
			$row['booking_date'],
			$row['amount'],
			$row['currency'],
			$text($row['name']),
			$text($row['iban']),
			$text($row['text']),
			$text($row['invoice']),
			$row['order_id'],
			$row['outstanding'],
			$row['status_before'],
			$row['status_after'],
			$row['result'],
			$row['reason']
		);
		
		echo implode("\t", $columns);
		echo "\n";
	}
