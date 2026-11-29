-- Migration for an existing E04/E05 database: adds the API key column used by the E06 REST API.
-- Run it in phpMyAdmin (SQL tab) with the todo_app database selected. (Or simply re-import data.sql.)

ALTER TABLE users
    ADD COLUMN api_key_hash CHAR(64) NULL AFTER name,
    ADD UNIQUE KEY uq_users_api_key (api_key_hash);

-- Demo API keys: Farrel -> todo-farrel-key-2026, Dinda -> todo-dinda-key-2026, Raka -> todo-raka-key-2026
UPDATE users SET api_key_hash = '68beb7c1b9cfe1d5b15a8a298b57893fe719a87f453959023c968aa2401ffd31' WHERE id = 1;
UPDATE users SET api_key_hash = 'b85faea2709dbf5380c0c14116da7ff15210f49028c10a837df0193b29285e5c' WHERE id = 2;
UPDATE users SET api_key_hash = '8f5fade471a4170cc02784eace7d6c6b14df683d2738395a70d354b8b1426e9d' WHERE id = 3;
