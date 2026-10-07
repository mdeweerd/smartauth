-- No entity column: the counters are keyed by client address and login,
-- which are not tenant data. A login is unique across entities in llx_user.
CREATE TABLE llx_smartauth_ratelimit (
    rowid integer AUTO_INCREMENT PRIMARY KEY,
    identifier varchar(255) NOT NULL,
    action varchar(50) NOT NULL,
    attempt_time integer NOT NULL,
    success tinyint(1) DEFAULT 0
) ENGINE=innodb;

