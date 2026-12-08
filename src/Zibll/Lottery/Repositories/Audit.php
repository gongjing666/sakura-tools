<?php
/**
 * Audit table writes.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Repositories;

use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * SQL for lottery_audit only; Audit_Service sanitizes and builds context.
 */
final class Audit {

	/**
	 * Database contract.
	 *
	 * @var Db
	 */
	private Db $db;

	/**
	 * Table gateway.
	 *
	 * @var Schema
	 */
	private Schema $schema;

	/**
	 * Store dependencies only.
	 *
	 * @param Db     $db     Database contract.
	 * @param Schema $schema Table gateway.
	 */
	public function __construct( Db $db, Schema $schema ) {
		$this->db     = $db;
		$this->schema = $schema;
	}

	/**
	 * Insert one audit row.
	 *
	 * @param array<string,mixed> $row    Sanitized row.
	 * @param array<int,string>   $format Format specifiers.
	 * @return int|false
	 */
	public function insert( array $row, array $format = array() ) {
		return $this->db->insert( $this->schema->table( 'audit' ), $row, $format );
	}

}
