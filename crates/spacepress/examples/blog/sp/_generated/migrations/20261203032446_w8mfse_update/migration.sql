CREATE TABLE `{prefix}sp__meta_authors` (
	`post_id` BIGINT UNSIGNED NOT NULL,
	`_live` TINYINT(1) DEFAULT 1,
	`email` VARCHAR(191),
	`bio` LONGTEXT,
	`avatar` BIGINT,
	`userId` BIGINT,
	PRIMARY KEY (`post_id`),
	UNIQUE KEY `email_unique` (`email`, `_live`),
	KEY `userId_queried` (`userId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--> statement-breakpoint
CREATE TABLE `{prefix}sp__meta_posts` (
	`post_id` BIGINT UNSIGNED NOT NULL,
	`_live` TINYINT(1) DEFAULT 1,
	`excerpt` LONGTEXT,
	`cover` BIGINT,
	`tags` LONGTEXT,
	`authorId` BIGINT UNSIGNED,
	`seo` LONGTEXT,
	`deck` BIGINT,
	`gallery` LONGTEXT,
	`sections` LONGTEXT,
	`createdAt` CHAR(24),
	`updatedAt` CHAR(24),
	PRIMARY KEY (`post_id`),
	KEY `authorId_ref_idx` (`authorId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
