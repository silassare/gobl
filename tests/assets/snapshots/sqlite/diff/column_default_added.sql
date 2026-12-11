-- >>>>@UP>>>>
-- table "gObL_items" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_items__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_items__gobl_rebuild";
CREATE TABLE "gObL_items__gobl_rebuild" (
"id" integer PRIMARY KEY AUTOINCREMENT,
"status" varchar(20) NOT NULL DEFAULT 'active'
);



INSERT INTO "gObL_items__gobl_rebuild" ("id" , "status") SELECT "id" , "status" FROM "gObL_items";
DROP TABLE "gObL_items";
ALTER TABLE "gObL_items__gobl_rebuild" RENAME TO "gObL_items";

-- >>>>@DOWN>>>>
-- table "gObL_items" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_items__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_items__gobl_rebuild";
CREATE TABLE "gObL_items__gobl_rebuild" (
"id" integer PRIMARY KEY AUTOINCREMENT,
"status" varchar(20) NOT NULL
);



INSERT INTO "gObL_items__gobl_rebuild" ("id" , "status") SELECT "id" , "status" FROM "gObL_items";
DROP TABLE "gObL_items";
ALTER TABLE "gObL_items__gobl_rebuild" RENAME TO "gObL_items";