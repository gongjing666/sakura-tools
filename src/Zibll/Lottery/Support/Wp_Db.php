<?php
/**
 * wpdb adapter for the lottery Db contract.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * Forwards the narrow contract to WordPress.
 */
final class Wp_Db implements Db {

	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Error from the latest database operation.
	 *
	 * @var string
	 */
	private string $last_error = '';

	/**
	 * Store the handle only.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Error text from the latest operation, empty when it succeeded.
	 *
	 * Callers that make a safety decision from a read can use this to avoid
	 * treating a failed query as an empty result.
	 *
	 * @return string
	 */
	public function last_error(): string {
		return $this->last_error;
	}

	/**
	 * Prepare a query through wpdb.
	 *
	 * @param string $query   SQL with placeholders.
	 * @param mixed  ...$args Placeholder values.
	 * @return string
	 */
	public function prepare( string $query, ...$args ): string {
		return (string) $this->wpdb->prepare( $query, ...$args );
	}

	/**
	 * Fetch one row.
	 *
	 * @param string $query Prepared query.
	 * @return object|null
	 */
	public function get_row( string $query ): ?object {
		$row = $this->wpdb->get_row( $query );
		$this->capture_error();

		return is_object( $row ) ? $row : null;
	}

	/**
	 * Fetch one scalar.
	 *
	 * @param string $query Prepared query.
	 * @return mixed
	 */
	public function get_var( string $query ) {
		$value = $this->wpdb->get_var( $query );
		$this->capture_error();

		return $value;
	}

	/**
	 * Fetch multiple rows.
	 *
	 * @param string $query Prepared query.
	 * @return array<int,object>
	 */
	public function get_results( string $query ): array {
		$rows = $this->wpdb->get_results( $query );
		$this->capture_error();

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Run a write query.
	 *
	 * @param string $query Prepared query.
	 * @return int|false
	 */
	public function query( string $query ) {
		$result = $this->wpdb->query( $query );
		$this->capture_error();

		return $result;
	}

	/**
	 * Insert one row.
	 *
	 * @param string              $table  Table name.
	 * @param array<string,mixed> $data   Column values.
	 * @param array<int,string>   $format Format specifiers.
	 * @return int|false
	 */
	public function insert( string $table, array $data, array $format = array() ) {
		$result = $this->wpdb->insert( $table, $data, $format );
		$this->capture_error();

		return false === $result ? false : (int) $this->wpdb->insert_id;
	}

	/**
	 * Update rows.
	 *
	 * @param string              $table        Table name.
	 * @param array<string,mixed> $data         Column values.
	 * @param array<string,mixed> $where        Where clause.
	 * @param array<int,string>   $format       Format specifiers.
	 * @param array<int,string>   $where_format Where format specifiers.
	 * @return int|false
	 */
	public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() ) {
		$result = $this->wpdb->update( $table, $data, $where, $format, $where_format );
		$this->capture_error();

		return $result;
	}

	/**
	 * Capture wpdb's latest error text.
	 *
	 * @return void
	 */
	private function capture_error(): void {
		$this->last_error = (string) $this->wpdb->last_error;
	}
}
