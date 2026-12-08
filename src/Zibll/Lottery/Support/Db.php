<?php
/**
 * Narrow database contract used by lottery repositories.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * The subset of wpdb the repositories need; production uses Wp_Db, tests use a fake.
 */
interface Db {

	/**
	 * Prepare a query.
	 *
	 * @param string $query  SQL with placeholders.
	 * @param mixed  ...$args Placeholder values.
	 * @return string
	 */
	public function prepare( string $query, ...$args ): string;

	/**
	 * Fetch one row.
	 *
	 * @param string $query Prepared query.
	 * @return object|null
	 */
	public function get_row( string $query ): ?object;

	/**
	 * Fetch one scalar.
	 *
	 * @param string $query Prepared query.
	 * @return mixed
	 */
	public function get_var( string $query );

	/**
	 * Fetch multiple rows.
	 *
	 * @param string $query Prepared query.
	 * @return array<int,object>
	 */
	public function get_results( string $query ): array;

	/**
	 * Run a write query.
	 *
	 * @param string $query Prepared query.
	 * @return int|false Rows affected, or false on error.
	 */
	public function query( string $query );

	/**
	 * Insert one row.
	 *
	 * @param string              $table  Table name.
	 * @param array<string,mixed> $data   Column values.
	 * @param array<int,string>   $format Format specifiers.
	 * @return int|false
	 */
	public function insert( string $table, array $data, array $format = array() );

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
	public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() );
}
