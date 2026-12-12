-- 0.8: Sign in with Apple (config 'apple_login'). Run once on an existing database before switching it on.
ALTER TABLE users ADD COLUMN apple_id VARCHAR(255) NULL UNIQUE AFTER microsoft_id;
