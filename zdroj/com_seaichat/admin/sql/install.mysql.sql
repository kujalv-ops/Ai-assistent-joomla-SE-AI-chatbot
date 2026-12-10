CREATE TABLE IF NOT EXISTS `#__seaichat_kb_sources` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL DEFAULT '',
  `source_type` varchar(20) NOT NULL DEFAULT 'url',
  `url` varchar(1000) NOT NULL DEFAULT '',
  `content` mediumtext NULL,
  `categories` varchar(1000) NOT NULL DEFAULT '' COMMENT 'Comma-separated Joomla category IDs for articles source type',
  `params` text NULL DEFAULT NULL COMMENT 'JSON per-source options (e.g. Mosets Tree contact/subcategory settings)',
  `published` tinyint(3) NOT NULL DEFAULT 1,
  `access` tinyint(3) NOT NULL DEFAULT 0 COMMENT '0=public, 1=members only',
  `language` char(7) NOT NULL DEFAULT '*' COMMENT 'Language tag, or * for all languages',
  `last_crawled` datetime NULL DEFAULT NULL,
  `page_count` int(11) NOT NULL DEFAULT 0,
  `chunk_count` int(11) NOT NULL DEFAULT 0,
  `crawl_status` varchar(20) NOT NULL DEFAULT 'pending',
  `crawl_error` text NULL,
  `reindex_run` text NULL DEFAULT NULL,
  `created` datetime NOT NULL,
  `ordering` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_published` (`published`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__seaichat_kb_pages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `source_id` int(11) NOT NULL,
  `url` varchar(1000) NOT NULL DEFAULT '',
  `title` varchar(500) NOT NULL DEFAULT '',
  `content_hash` varchar(64) NOT NULL DEFAULT '',
  `crawled` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_source_id` (`source_id`),
  KEY `idx_url` (`url`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__seaichat_kb_chunks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `source_id` int(11) NOT NULL,
  `page_id` int(11) NOT NULL,
  `page_title` varchar(500) NOT NULL DEFAULT '',
  `page_url` varchar(1000) NOT NULL DEFAULT '',
  `content` mediumtext NOT NULL,
  `keywords` text NOT NULL,
  `chunk_index` int(11) NOT NULL DEFAULT 0,
  `token_count` int(11) NOT NULL DEFAULT 0,
  `access` tinyint(3) NOT NULL DEFAULT 0 COMMENT '0=public, 1=members only',
  `content_date` datetime NULL DEFAULT NULL COMMENT 'Publication date of the underlying content (e.g. article publish date), for recency-aware retrieval',
  `language` char(7) NOT NULL DEFAULT '*' COMMENT 'Language of the indexed item, or * for all languages',
  PRIMARY KEY (`id`),
  KEY `idx_source_id` (`source_id`),
  KEY `idx_page_id` (`page_id`),
  KEY `idx_content_date` (`content_date`),
  FULLTEXT KEY `ft_content` (`content`, `keywords`, `page_title`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__seaichat_chat_sessions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `session_key` varchar(64) NOT NULL,
  `user_id` int(11) NOT NULL DEFAULT 0,
  `messages` mediumtext NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `language` char(7) NOT NULL DEFAULT '' COMMENT 'Language of the page the conversation was held on',
  `created` datetime NOT NULL,
  `modified` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_session_key` (`session_key`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__seaichat_rate_limits` (
  `ip_hash` char(64) NOT NULL COMMENT 'Salted SHA-256 of the user id or IP address',
  `bucket` int(11) NOT NULL COMMENT 'Hour number (unix time / 3600)',
  `hits` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`ip_hash`, `bucket`),
  KEY `idx_bucket` (`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__seaichat_ctas` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL DEFAULT '',
  `keywords` varchar(1000) NOT NULL DEFAULT '',
  `button_label` varchar(255) NOT NULL DEFAULT '',
  `button_url` varchar(1000) NOT NULL DEFAULT '',
  `button_icon` varchar(100) NOT NULL DEFAULT 'fa-arrow-up-right-from-square',
  `button_target` varchar(10) NOT NULL DEFAULT '_self',
  `language` char(7) NOT NULL DEFAULT '*' COMMENT 'Language tag, or * for all languages',
  `published` tinyint(3) NOT NULL DEFAULT 1,
  `ordering` int(11) NOT NULL DEFAULT 0,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_published` (`published`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__seaichat_i18n` (
  `language` char(7) NOT NULL COMMENT 'Language tag',
  `setting` varchar(64) NOT NULL COMMENT 'Component setting name, e.g. aichat_welcome_message',
  `value` mediumtext NOT NULL,
  PRIMARY KEY (`language`, `setting`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
