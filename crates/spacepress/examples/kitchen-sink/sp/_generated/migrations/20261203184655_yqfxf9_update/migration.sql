CREATE TABLE `{prefix}sp__meta_events` (
	`post_id` BIGINT UNSIGNED NOT NULL,
	`_live` TINYINT(1) DEFAULT 1,
	`startsOn` CHAR(10),
	`venue` LONGTEXT,
	`poster` BIGINT,
	`gallery` LONGTEXT,
	`handout` BIGINT,
	`format` VARCHAR(191),
	`equipment` LONGTEXT,
	`registrationOpen` TINYINT(1),
	`demoUrl` LONGTEXT,
	`ingredients` LONGTEXT,
	`host` LONGTEXT,
	`sections` LONGTEXT,
	PRIMARY KEY (`post_id`),
	KEY `registrationOpen_queried` (`registrationOpen`),
	KEY `startsOn_queried` (`startsOn`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--> statement-breakpoint
CREATE TABLE `{prefix}sp__meta_posts` (
	`post_id` BIGINT UNSIGNED NOT NULL,
	`_live` TINYINT(1) DEFAULT 1,
	`minutes` BIGINT,
	PRIMARY KEY (`post_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--> statement-breakpoint
CREATE TABLE `{prefix}sp__meta_recipes` (
	`post_id` BIGINT UNSIGNED NOT NULL,
	`_live` TINYINT(1) DEFAULT 1,
	`excerpt` LONGTEXT,
	`servings` BIGINT,
	PRIMARY KEY (`post_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
