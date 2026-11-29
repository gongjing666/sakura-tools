<?php
/**
 * Ordering for the recent-history table.
 *
 * @package Sakura_Image_Optimizer
 */

namespace Sakura\ImageOptimizer\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sorts raw log rows before Stats_Payload paginates them, so a sort never
 * mixes pages. The history is the recent-100 window the repository returns.
 */
final class History_Sort {

	/**
	 * Columns that can be ordered.
	 *
	 * @var array<int,string>
	 */
	public const KEYS = array( 'time', 'image', 'source', 'size', 'status' );

	/**
	 * Accepted directions.
	 *
	 * @var array<int,string>
	 */
	public const DIRECTIONS = array( 'asc', 'desc' );

	/**
	 * Normalise a requested key and direction.
	 *
	 * @param string $sort Requested column.
	 * @param string $dir  Requested direction.
	 * @return array{key:string,dir:string}
	 */
	public static function normalize( string $sort, string $dir ): array {
		return array(
			'key' => in_array( $sort, self::KEYS, true ) ? $sort : 'time',
			'dir' => 'asc' === strtolower( $dir ) ? 'asc' : 'desc',
		);
	}

	/**
	 * Sort log rows; ties keep the repository's time-descending order.
	 *
	 * @param array<int,array<string,mixed>> $logs      Raw log rows.
	 * @param string                          $sort      Requested column.
	 * @param string                          $dir       Requested direction.
	 * @param callable(int):string|null       $title_for Resolve an attachment title.
	 * @return array<int,array<string,mixed>>
	 */
	public static function sort( array $logs, string $sort, string $dir, ?callable $title_for = null ): array {
		$order    = self::normalize( $sort, $dir );
		$resolver = $title_for ?? static function ( int $attachment_id ): string {
			return $attachment_id > 0 ? (string) get_the_title( $attachment_id ) : '';
		};
		$decorated = array();

		foreach ( $logs as $index => $log ) {
			if ( ! is_array( $log ) ) {
				continue;
			}
			$decorated[] = array(
				'log'   => $log,
				'value' => self::value( $log, $order['key'], $resolver ),
				'index' => $index,
			);
		}

		$desc = 'desc' === $order['dir'];
		usort(
			$decorated,
			static function ( array $a, array $b ) use ( $desc ): int {
				$numeric = ( is_int( $a['value'] ) || is_float( $a['value'] ) )
					&& ( is_int( $b['value'] ) || is_float( $b['value'] ) );
				$cmp     = $numeric
					? $a['value'] <=> $b['value']
					: strnatcasecmp( (string) $a['value'], (string) $b['value'] );

				if ( 0 === $cmp ) {
					return $a['index'] <=> $b['index'];
				}

				return $desc ? -$cmp : $cmp;
			}
		);

		return array_map( static fn ( array $row ): array => $row['log'], $decorated );
	}

	/**
	 * The value a column sorts on.
	 *
	 * Size sorts by bytes saved (source - target), not by either display value:
	 * the column is a change, so the meaningful order is the amount saved.
	 * Status sorts by the saving percentage shown in the badge (ratio), not by
	 * the success/skipped/failed state; old rows without a ratio are recomputed.
	 *
	 * @param array<string,mixed>  $log       Log.
	 * @param string               $sort      Normalised key.
	 * @param callable(int):string $title_for Title resolver.
	 * @return int|float|string
	 */
	private static function value( array $log, string $sort, callable $title_for ): int|float|string {
		switch ( $sort ) {
			case 'image':
				$attachment_id = (int) ( $log['attachment_id'] ?? 0 );
				$title         = $attachment_id > 0 ? trim( $title_for( $attachment_id ) ) : '';
				return '' !== $title ? $title : '#' . $attachment_id;
			case 'source':
				return ( $log['mode'] ?? '' ) === 'batch' ? 'batch' : 'upload';
			case 'size':
				return (int) ( $log['source_size'] ?? 0 ) - (int) ( $log['target_size'] ?? 0 );
			case 'status':
				$ratio = $log['ratio'] ?? null;
				if ( is_numeric( $ratio ) ) {
					return round( (float) $ratio, 1 );
				}
				$source = (int) ( $log['source_size'] ?? 0 );
				$target = (int) ( $log['target_size'] ?? 0 );
				return $source > 0 ? round( ( 1 - $target / $source ) * 100, 1 ) : 0.0;
			default:
				return (string) ( $log['time'] ?? '' );
		}
	}
}
