-- >>>>@UP>>>>
-- unique key constraint added
CREATE UNIQUE INDEX "uc_gObL_users_0c83f57c786a0b4a39efab23731c7ebc" ON "gObL_users" ("user_email");

-- >>>>@DOWN>>>>
-- unique key constraint deleted
DROP INDEX "uc_gObL_users_0c83f57c786a0b4a39efab23731c7ebc";