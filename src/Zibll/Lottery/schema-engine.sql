CREATE TABLE {{prefix}}sakura_lottery_campaigns (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_key varchar(100) NOT NULL,
  name varchar(190) NOT NULL,
  status varchar(24) NOT NULL DEFAULT 'draft',
  starts_at datetime NULL,
  ends_at datetime NULL,
  current_snapshot_id bigint(20) unsigned NULL,
  policy_json longtext NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY campaign_key (campaign_key),
  KEY status_window (status, starts_at, ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE {{prefix}}sakura_lottery_prize_catalog (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  prize_key varchar(100) NOT NULL,
  name varchar(190) NOT NULL,
  prize_type varchar(32) NOT NULL DEFAULT 'none',
  prize_value decimal(20,2) NOT NULL DEFAULT 0,
  fulfillment_json longtext NULL,
  display_json longtext NULL,
  status tinyint(1) unsigned NOT NULL DEFAULT 1,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY prize_key (prize_key),
  KEY type_status (prize_type, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE {{prefix}}sakura_lottery_pools (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  pool_key varchar(100) NOT NULL,
  name varchar(190) NOT NULL,
  game varchar(24) NOT NULL,
  purpose varchar(24) NOT NULL DEFAULT 'main',
  status tinyint(1) unsigned NOT NULL DEFAULT 1,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY campaign_pool (campaign_id, pool_key),
  KEY campaign_game (campaign_id, game, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE {{prefix}}sakura_lottery_inventory_buckets (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  prize_catalog_id bigint(20) unsigned NOT NULL,
  inventory_key varchar(100) NOT NULL,
  stock_total bigint(20) NOT NULL DEFAULT -1,
  stock_remaining bigint(20) NOT NULL DEFAULT -1,
  lock_version bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY campaign_inventory (campaign_id, inventory_key),
  KEY prize_scope (prize_catalog_id, campaign_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE {{prefix}}sakura_lottery_pool_items (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  pool_id bigint(20) unsigned NOT NULL,
  prize_catalog_id bigint(20) unsigned NOT NULL,
  inventory_bucket_id bigint(20) unsigned NULL,
  item_key varchar(100) NOT NULL,
  audience varchar(16) NOT NULL DEFAULT 'both',
  weight bigint(20) unsigned NOT NULL DEFAULT 1,
  per_user_limit int(10) unsigned NOT NULL DEFAULT 0,
  conflict_policy varchar(24) NOT NULL DEFAULT 'refund',
  fallback_item_id bigint(20) unsigned NULL,
  sort_order int(11) NOT NULL DEFAULT 0,
  status tinyint(1) unsigned NOT NULL DEFAULT 1,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY pool_item_key (pool_id, item_key),
  KEY pool_active (pool_id, status, sort_order),
  KEY prize_catalog_id (prize_catalog_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE {{prefix}}sakura_lottery_probability_snapshots (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  version int(10) unsigned NOT NULL,
  algorithm_version varchar(48) NOT NULL DEFAULT 'crypto_v1',
  snapshot_json longtext NOT NULL,
  public_probability_json longtext NOT NULL,
  snapshot_hash char(64) NOT NULL,
  published_by bigint(20) unsigned NOT NULL,
  published_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY campaign_version (campaign_id, version),
  UNIQUE KEY snapshot_hash (snapshot_hash),
  KEY campaign_published (campaign_id, published_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE {{prefix}}sakura_lottery_budget_counters (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  period_key varchar(40) NOT NULL,
  asset_type varchar(24) NOT NULL,
  shard smallint(5) unsigned NOT NULL DEFAULT 0,
  budget_limit decimal(20,2) NOT NULL DEFAULT 0,
  reserved decimal(20,2) NOT NULL DEFAULT 0,
  spent decimal(20,2) NOT NULL DEFAULT 0,
  released decimal(20,2) NOT NULL DEFAULT 0,
  lock_version bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY campaign_period_asset_shard (campaign_id, period_key, asset_type, shard)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE {{prefix}}sakura_lottery_grants (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  idempotency_key char(64) NOT NULL,
  request_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  prize_catalog_id bigint(20) unsigned NOT NULL,
  operation varchar(48) NOT NULL,
  grant_status varchar(24) NOT NULL DEFAULT 'pending',
  payload longtext NULL,
  attempt_count int(10) unsigned NOT NULL DEFAULT 0,
  next_attempt_at datetime NULL,
  last_error varchar(255) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY idempotency_key (idempotency_key),
  KEY status_retry (grant_status, next_attempt_at),
  KEY request_id (request_id),
  KEY user_created (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE {{prefix}}sakura_lottery_request_events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  request_id bigint(20) unsigned NOT NULL,
  event_seq int(10) unsigned NOT NULL,
  event_type varchar(48) NOT NULL,
  event_status varchar(24) NOT NULL,
  context longtext NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY request_sequence (request_id, event_seq),
  KEY type_created (event_type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- One mutable current board per campaign and board key.
CREATE TABLE {{prefix}}sakura_lottery_boards (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  board_key varchar(100) NOT NULL,
  name varchar(190) NOT NULL,
  tile_count smallint(5) unsigned NOT NULL,
  rules_json longtext NULL,
  snapshot_hash char(64) NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY campaign_board (campaign_id, board_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE {{prefix}}sakura_lottery_board_tiles (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  board_id bigint(20) unsigned NOT NULL,
  tile_index smallint(5) unsigned NOT NULL,
  name varchar(190) NOT NULL,
  effect_type varchar(32) NOT NULL DEFAULT 'empty',
  effect_params longtext NULL,
  display_json longtext NULL,
  status tinyint(1) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY board_tile (board_id, tile_index),
  KEY board_status (board_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
