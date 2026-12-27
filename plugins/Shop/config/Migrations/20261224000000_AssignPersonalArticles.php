<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

/**
 * Assign the personal article "XDBL" (mixed double) of old orders to the players.
 *
 * Old orders have one order article XDBL with quantity n and no person.
 * If an order has exactly as many (not cancelled) XDBL units without person as 
 * (not cancelled) players with a person_id, which don't have an XDBL yet,
 * the XDBL row is split into n rows with quantity 1, each assigned to one 
 * player. The description is not changed, the person is added for display 
 * (OrderArticleHelper).
 * Other orders are left unchanged. At the end a summary is printed: 
 * how many articles were assigned, how many were ambiguous (more players 
 * than articles) and how many had not enough players.
 *
 * Changes are recorded in shop_migration_personal_articles, so down() can 
 * revert them.
 */
class AssignPersonalArticles extends AbstractMigration {
	private const ARTICLE = 'XDBL';
	private const LOG_TABLE = 'shop_migration_personal_articles';

	// Summary: number of articles (units)
	private array $stats = [
		'assigned' => 0,	// assigned to a person
		'ambiguous' => 0,	// more players than articles, left open
		'unmatched' => 0	// less (or no) players than articles, left open
	];

	public function up() : void {
		$this->table(self::LOG_TABLE)
			// The order article which was updated or inserted
			->addColumn('order_article_id', 'integer', ['null' => false])
			// The original order article it was split from
			->addColumn('source_id', 'integer', ['null' => false])
			// Original values of the source row (only in its own record)
			->addColumn('quantity', 'integer', ['null' => true, 'default' => null])
			->addColumn('total', 'decimal', [
				'null' => true, 'default' => null, 'precision' => 15, 'scale' => 2
			])
			->addColumn('description', 'string', ['null' => true, 'default' => null])
			->create()
		;

		// Personal XDBL articles for players only
		$articles = $this->fetchAll(
			"SELECT id, tournament_id FROM shop_articles " .
			" WHERE name = '" . self::ARTICLE . "' AND personal = 1 " .
			"   AND (type_names IS NULL OR type_names = '' OR type_names = 'PLA')"
		);

		foreach ($articles as $article) {
			$xid = (int) $article['id'];

			$pla = $this->fetchRow(
				"SELECT id FROM shop_articles WHERE name = 'PLA' AND tournament_id = " . 
				(int) $article['tournament_id']
			);

			if (empty($pla))
				continue;

			$pid = (int) $pla['id'];

			$orders = $this->fetchAll(
				"SELECT DISTINCT order_id FROM shop_order_articles " .
				" WHERE article_id = $xid AND cancelled IS NULL AND person_id IS NULL " .
				" ORDER BY order_id"
			);

			foreach ($orders as $order) {
				$this->_assignOrder((int) $order['order_id'], $xid, $pid);
			}
		}

		$this->getOutput()->writeln(sprintf(
			'%s: %d assigned to a person, %d ambiguous (more players than %s), ' .
			'%d without matching players; ambiguous and unmatched were left open',
			self::ARTICLE, 
			$this->stats['assigned'], 
			$this->stats['ambiguous'], self::ARTICLE, 
			$this->stats['unmatched']
		));
	}


	private function _assignOrder(int $oid, int $xid, int $pid) : void {
		// XDBL rows without person
		$rows = $this->fetchAll(
			"SELECT id, quantity, total, description FROM shop_order_articles " .
			" WHERE order_id = $oid AND article_id = $xid " .
			"   AND cancelled IS NULL AND person_id IS NULL " .
			" ORDER BY id"
		);

		// Players of this order, which don't have an XDBL yet
		$players = $this->fetchAll(
			"SELECT oa.person_id, p.display_name " .
			"  FROM shop_order_articles oa INNER JOIN people p ON p.id = oa.person_id " .
			" WHERE oa.order_id = $oid AND oa.article_id = $pid " .
			"   AND oa.cancelled IS NULL " .
			"   AND oa.person_id NOT IN ( " .
			"       SELECT person_id FROM shop_order_articles " .
			"        WHERE order_id = $oid AND article_id = $xid " .
			"          AND cancelled IS NULL AND person_id IS NOT NULL) " .
			" ORDER BY oa.id"
		);

		$units = array_sum(array_map(fn($r) => (int) $r['quantity'], $rows));

		if ($units === 0)
			return;

		if ($units < count($players)) {
			$this->stats['ambiguous'] += $units;
			return;
		}

		if ($units > count($players)) {
			$this->stats['unmatched'] += $units;
			return;
		}

		$next = 0;

		foreach ($rows as $row) {
			$sid = (int) $row['id'];

			// Record original values of the source row
			$this->table(self::LOG_TABLE)->insert([
				'order_article_id' => $sid,
				'source_id' => $sid,
				'quantity' => (int) $row['quantity'],
				'total' => $row['total'],
				'description' => $row['description']
			])->saveData();

			// The description is not changed, the person is added for display only
			for ($q = 0; $q < (int) $row['quantity']; ++$q) {
				$player = $players[$next++];

				if ($q === 0) {
					// First unit: the source row itself
					$this->execute(
						"UPDATE shop_order_articles " .
						"   SET quantity = 1, total = price, person_id = ? " .
						" WHERE id = ?",
						[(int) $player['person_id'], $sid]
					);
				} else {
					// Further units: copies of the source row
					$this->execute(
						"INSERT INTO shop_order_articles " .
						"  (order_id, article_id, article_variant_id, detail, person_id, " .
						"   description, quantity, price, total, cancelled, cancellation_fee, " .
						"   modified, created) " .
						"SELECT order_id, article_id, article_variant_id, detail, ?, " .
						"   description, 1, price, price, cancelled, cancellation_fee, " .
						"   modified, created " .
						"  FROM shop_order_articles WHERE id = ?",
						[(int) $player['person_id'], $sid]
					);

					$newId = (int) $this->getAdapter()->getConnection()->lastInsertId();

					$this->table(self::LOG_TABLE)->insert([
						'order_article_id' => $newId,
						'source_id' => $sid
					])->saveData();
				}
			}
		}

		$this->stats['assigned'] += $units;
	}


	public function down() : void {
		if (!$this->hasTable(self::LOG_TABLE))
			return;

		// Remove inserted copies
		$this->execute(
			"DELETE oa FROM shop_order_articles oa " .
			" INNER JOIN " . self::LOG_TABLE . " m ON m.order_article_id = oa.id " .
			" WHERE m.order_article_id <> m.source_id"
		);

		// Restore source rows
		$this->execute(
			"UPDATE shop_order_articles oa " .
			" INNER JOIN " . self::LOG_TABLE . " m ON m.order_article_id = oa.id " .
			"   SET oa.quantity = m.quantity, oa.total = m.total, " .
			"       oa.description = m.description, oa.person_id = NULL " .
			" WHERE m.order_article_id = m.source_id"
		);

		$this->table(self::LOG_TABLE)->drop()->save();
	}
}
