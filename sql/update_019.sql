-- IPv6 addresses take up to 45 characters (varchar(45) as in the other tables).
ALTER TABLE llx_smartauth_logs MODIFY COLUMN ip VARCHAR(45);
