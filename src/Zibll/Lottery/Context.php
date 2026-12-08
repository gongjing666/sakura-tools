<?php
/**
 * Lottery composition root.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery;

use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Budgets;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Daily;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Events;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Pools;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Pool_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Board_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Records_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Snapshot_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Theme_Assets;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Wp_Theme_Assets;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Wp_Transaction;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Grants;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Audit;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Board;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Prizes;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Requests;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Snapshots;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Rng_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\System_Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Wp_Db;

/**
 * Builds the lottery object graph in one place.
 *
 * Services and repositories never construct their own dependencies; the only
 * static entry point is create().
 */
final class Context {

	/**
	 * Database contract.
	 *
	 * @var Db
	 */
	private Db $db;

	/**
	 * Settings repository.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Table gateway.
	 *
	 * @var Schema
	 */
	private Schema $schema;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Randomness service.
	 *
	 * @var Rng_Service
	 */
	private Rng_Service $rng;

	/**
	 * Requests repository.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Snapshots repository.
	 *
	 * @var Snapshots
	 */
	private Snapshots $snapshots;

	/**
	 * Budgets repository.
	 *
	 * @var Budgets
	 */
	private Budgets $budgets;

	/**
	 * Grants repository.
	 *
	 * @var Grants
	 */
	private Grants $grants;

	/**
	 * Raw WordPress handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb_handle;

	/**
	 * Pools repository.
	 *
	 * @var Pools
	 */
	private Pools $pools;

	/**
	 * Theme assets adapter.
	 *
	 * @var Theme_Assets|null
	 */
	private ?Theme_Assets $theme_assets = null;

	/**
	 * Pool service.
	 *
	 * @var Pool_Service|null
	 */
	private ?Pool_Service $pool_service = null;

	/**
	 * Board service.
	 *
	 * @var Board_Service|null
	 */
	private ?Board_Service $board_service = null;

	/**
	 * Records service.
	 *
	 * @var Records_Service|null
	 */
	private ?Records_Service $records_service = null;

	/**
	 * Fulfillment queue.
	 *
	 * @var \Sakura\ImageOptimizer\Zibll\Lottery\Services\Fulfillment_Service|null
	 */
	private ?\Sakura\ImageOptimizer\Zibll\Lottery\Services\Fulfillment_Service $fulfillment_service = null;

	/**
	 * Prizes repository.
	 *
	 * @var Prizes
	 */
	private Prizes $prizes;

	/**
	 * Board repository.
	 *
	 * @var Board
	 */
	private Board $board;

	/**
	 * Audit repository.
	 *
	 * @var Audit
	 */
	private Audit $audit;

	/**
	 * Daily counters.
	 *
	 * @var Daily
	 */
	private Daily $daily;

	/**
	 * Request events.
	 *
	 * @var Events
	 */
	private Events $events;

	/**
	 * Assemble the graph; constructors do no IO.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 */
	private function __construct( \wpdb $wpdb ) {
		$this->wpdb_handle = $wpdb;
		$this->db        = new Wp_Db( $wpdb );
		$this->settings  = new Settings();
		$this->schema    = new Schema( (string) $wpdb->prefix );
		$this->clock     = new System_Clock();
		$this->rng       = new Rng_Service( (string) wp_salt( 'nonce' ) );
		$this->requests  = new Requests( $this->db, $this->schema );
		$this->snapshots = new Snapshots( $this->db, $this->schema );
		$this->budgets   = new Budgets( $this->db, $this->schema, $this->clock );
		$this->grants    = new Grants( $this->db, $this->schema, $this->clock );
		$this->prizes    = new Prizes( $this->db, $this->schema, $this->clock, $this->theme_assets() );
		$this->board     = new Board( $this->db, $this->schema, $this->clock );
		$this->audit     = new Audit( $this->db, $this->schema );
		$this->daily     = new Daily( $this->db, $this->schema, $this->clock );
		$this->events    = new Events( $this->db, $this->schema, $this->clock );
		$this->pools     = new Pools( $this->db, $this->schema );
	}

	/**
	 * Only allowed static entry point: wiring.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 * @return self
	 */
	public static function create( \wpdb $wpdb ): self {
		return new self( $wpdb );
	}

	/**
	 * Database contract.
	 *
	 * @return Db
	 */
	public function db(): Db {
		return $this->db;
	}

	/**
	 * WordPress database handle for adapters.
	 *
	 * @return \wpdb
	 */
	public function wpdb(): \wpdb {
		return $this->wpdb_handle;
	}

	/**
	 * Settings repository.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Table gateway.
	 *
	 * @return Schema
	 */
	public function schema(): Schema {
		return $this->schema;
	}

	/**
	 * Clock.
	 *
	 * @return Clock
	 */
	public function clock(): Clock {
		return $this->clock;
	}

	/**
	 * Randomness service.
	 *
	 * @return Rng_Service
	 */
	public function rng(): Rng_Service {
		return $this->rng;
	}

	/**
	 * Requests repository.
	 *
	 * @return Requests
	 */
	public function requests(): Requests {
		return $this->requests;
	}

	/**
	 * Snapshots repository.
	 *
	 * @return Snapshots
	 */
	public function snapshots(): Snapshots {
		return $this->snapshots;
	}

	/**
	 * Budgets repository.
	 *
	 * @return Budgets
	 */
	public function budgets(): Budgets {
		return $this->budgets;
	}

	/**
	 * Grants repository.
	 *
	 * @return Grants
	 */
	public function grants(): Grants {
		return $this->grants;
	}

	/**
	 * Prizes repository.
	 *
	 * @return Prizes
	 */
	public function prizes(): Prizes {
		return $this->prizes;
	}

	/**
	 * Board repository.
	 *
	 * @return Board
	 */
	public function board(): Board {
		return $this->board;
	}

	/**
	 * Audit repository.
	 *
	 * @return Audit
	 */
	public function audit(): Audit {
		return $this->audit;
	}

	/**
	 * Daily counters.
	 *
	 * @return Daily
	 */
	public function daily(): Daily {
		return $this->daily;
	}

	/**
	 * Request events.
	 *
	 * @return Events
	 */
	public function events(): Events {
		return $this->events;
	}

	/**
	 * Pools repository.
	 *
	 * @return Pools
	 */
	public function pools(): Pools {
		return $this->pools;
	}

	/**
	 * Theme assets adapter.
	 *
	 * @return Theme_Assets
	 */
	public function theme_assets(): Theme_Assets {
		if ( null === $this->theme_assets ) {
			$this->theme_assets = new Wp_Theme_Assets( $this->wpdb_handle );
		}

		return $this->theme_assets;
	}

	/**
	 * Pool editing service.
	 *
	 * @return Pool_Service
	 */
	public function pool_service(): Pool_Service {
		if ( null === $this->pool_service ) {
			$this->pool_service = new Pool_Service(
				$this->db,
				$this->schema,
				$this->clock,
				new Wp_Transaction( $this->wpdb_handle ),
				$this->pools,
				new Snapshot_Service( $this->db, $this->schema, $this->clock, $this->pools, $this->settings() ),
				new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service( $this->audit, $this->clock ),
				$this->theme_assets()
			);
		}

		return $this->pool_service;
	}

	/**
	 * Dice board service.
	 *
	 * @return Board_Service
	 */
	public function board_service(): Board_Service {
		if ( null === $this->board_service ) {
			$this->board_service = new Board_Service(
				$this->db,
				$this->schema,
				$this->clock,
				new Wp_Transaction( $this->wpdb_handle ),
				$this->pools,
				$this->board,
				new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Board_Simulator(),
				$this->settings,
				new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service( $this->audit, $this->clock )
			);
		}

		return $this->board_service;
	}

	/**
	 * Records and audit service.
	 *
	 * @return Records_Service
	 */
	public function records_service(): Records_Service {
		if ( null === $this->records_service ) {
			$this->records_service = new Records_Service(
				$this->db,
				$this->schema,
				$this->clock,
				$this->events,
				new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service( $this->audit, $this->clock ),
				$this->rng,
				$this->claims_service(),
				new Wp_Transaction( $this->wpdb_handle ),
				$this->requests()
			);
		}

		return $this->records_service;
	}

	/**
	 * Fulfillment queue (physical shipping and virtual hand-over).
	 *
	 * @return \Sakura\ImageOptimizer\Zibll\Lottery\Services\Fulfillment_Service
	 */
	public function fulfillment_service(): \Sakura\ImageOptimizer\Zibll\Lottery\Services\Fulfillment_Service {
		if ( null === $this->fulfillment_service ) {
			$this->fulfillment_service = new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Fulfillment_Service(
				$this->db,
				$this->schema,
				$this->clock,
				$this->records_service(),
				$this->claims_service(),
				(string) $this->wpdb_handle->users
			);
		}

		return $this->fulfillment_service;
	}

	/**
	 * Settlement service shared by draw, recovery and CLI.
	 *
	 * @return \Sakura\ImageOptimizer\Zibll\Lottery\Services\Settlement_Service
	 */
	public function settlement_service(): \Sakura\ImageOptimizer\Zibll\Lottery\Services\Settlement_Service {
		$settings = $this->settings();
		$rng      = $this->rng();

		return new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Settlement_Service(
			new Wp_Transaction( $this->wpdb_handle ),
			$this->requests(),
			$this->prizes(),
			$this->daily(),
			$this->events(),
			new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Budget_Service( $this->budgets(), $settings ),
			new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Grant_Service( $this->grants(), $this->requests(), $this->events() ),
			$this->theme_assets(),
			new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Prize_Picker( $rng, $settings->bool( 'lottery_allow_repeat' ) ),
			$rng,
			$settings,
			$this->clock(),
			new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service( $this->audit(), $this->clock() ),
			$this->board(),
			new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Board_Simulator()
		);
	}

	/**
	 * Physical claim service.
	 *
	 * @return \Sakura\ImageOptimizer\Zibll\Lottery\Services\Claims_Service
	 */
	public function claims_service(): \Sakura\ImageOptimizer\Zibll\Lottery\Services\Claims_Service {
		return new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Claims_Service(
			$this->db,
			$this->schema,
			$this->clock,
			new Wp_Transaction( $this->wpdb_handle ),
			$this->requests(),
			$this->events(),
			new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service( $this->audit(), $this->clock() )
		);
	}

	/**
	 * Grant worker service.
	 *
	 * @return \Sakura\ImageOptimizer\Zibll\Lottery\Services\Grant_Service
	 */
	public function grant_service(): \Sakura\ImageOptimizer\Zibll\Lottery\Services\Grant_Service {
		return new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Grant_Service( $this->grants(), $this->requests(), $this->events() );
	}

	/**
	 * Admitted-request recovery scan.
	 *
	 * @return \Sakura\ImageOptimizer\Zibll\Lottery\Services\Recovery_Service
	 */
	public function recovery_service(): \Sakura\ImageOptimizer\Zibll\Lottery\Services\Recovery_Service {
		return new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Recovery_Service(
			$this->db,
			$this->schema,
			$this->clock,
			$this->requests(),
			$this->snapshots(),
			$this->settlement_service(),
			new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service( $this->audit(), $this->clock() )
		);
	}

	/**
	 * Cutover migration helper.
	 *
	 * @return \Sakura\ImageOptimizer\Zibll\Lottery\Services\Migration_Service
	 */
	public function migration_service(): \Sakura\ImageOptimizer\Zibll\Lottery\Services\Migration_Service {
		return new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Migration_Service(
			$this->db,
			$this->schema,
			$this->clock,
			$this->pools(),
			$this->settings(),
			new \Sakura\ImageOptimizer\Zibll\Lottery\Services\Snapshot_Service( $this->db, $this->schema, $this->clock, $this->pools(), $this->settings() )
		);
	}

}
