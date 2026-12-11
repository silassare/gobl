-- >>>>@UP>>>>
-- table "gObL_profiles" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_profiles__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_profiles__gobl_rebuild";
CREATE TABLE "gObL_profiles__gobl_rebuild" (
"id" integer PRIMARY KEY AUTOINCREMENT,
"bio" varchar(500) NULL DEFAULT NULL
);



INSERT INTO "gObL_profiles__gobl_rebuild" ("id" , "bio") SELECT "id" , "bio" FROM "gObL_profiles";
DROP TABLE "gObL_profiles";
ALTER TABLE "gObL_profiles__gobl_rebuild" RENAME TO "gObL_profiles";

-- >>>>@DOWN>>>>
-- table "gObL_profiles" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_profiles__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_profiles__gobl_rebuild";
CREATE TABLE "gObL_profiles__gobl_rebuild" (
"id" integer PRIMARY KEY AUTOINCREMENT,
"bio" varchar(500) NOT NULL
);



INSERT INTO "gObL_profiles__gobl_rebuild" ("id" , "bio") SELECT "id" , "bio" FROM "gObL_profiles";
DROP TABLE "gObL_profiles";
ALTER TABLE "gObL_profiles__gobl_rebuild" RENAME TO "gObL_profiles";