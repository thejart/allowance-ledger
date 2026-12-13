-- Posted transactions imported from the credit union's CSV export, each
-- optionally linked 1:1 to the ledger entry it corresponds to.
--
-- The foreign key needs both tables on InnoDB; the ledger was created as
-- MyISAM.  If your ledger table isn't named `ledger` (see .env line 4),
-- change both references below.

ALTER TABLE `ledger` ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `bank_transaction` (
  `id`              int(11)        NOT NULL AUTO_INCREMENT,
  `uid`             char(64)       NOT NULL COMMENT 'our own id: sha256 of the bank txn number, memo and occurrence',
  `bank_txn_number` varchar(128)   NOT NULL COMMENT 'the bank''s Transaction Number column, for reference',
  `posted_date`     date           NOT NULL,
  `purchase_date`   date           DEFAULT NULL COMMENT 'card swipe date parsed from the memo, when present',
  `amount`          decimal(10,2)  NOT NULL COMMENT 'signed: negative is a debit',
  `type`            varchar(64)    NOT NULL COMMENT 'the bank''s Description column, eg. Check Card Purchase',
  `memo`            varchar(255)   NOT NULL,
  `balance`         decimal(12,2)  DEFAULT NULL COMMENT 'account balance after this transaction',
  `check_number`    varchar(16)    DEFAULT NULL,
  `ledger_id`       int(11)        DEFAULT NULL,
  `dismissed_at`    datetime       DEFAULT NULL,
  `imported_at`     timestamp      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uid` (`uid`),
  UNIQUE KEY `ledger_id` (`ledger_id`),
  KEY `posted_date` (`posted_date`),
  CONSTRAINT `bank_transaction_ledger_fk` FOREIGN KEY (`ledger_id`)
    REFERENCES `ledger` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
