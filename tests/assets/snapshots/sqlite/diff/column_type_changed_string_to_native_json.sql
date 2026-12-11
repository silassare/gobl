-- >>>>@UP>>>>
-- table "gObL_docs" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_docs__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_docs__gobl_rebuild";
CREATE TABLE "gObL_docs__gobl_rebuild" (
"doc_id" integer PRIMARY KEY AUTOINCREMENT,
"doc_payload" text NOT NULL
);



INSERT INTO "gObL_docs__gobl_rebuild" ("doc_id" , "doc_payload") SELECT "doc_id" , "doc_payload" FROM "gObL_docs";
DROP TABLE "gObL_docs";
ALTER TABLE "gObL_docs__gobl_rebuild" RENAME TO "gObL_docs";

-- >>>>@DOWN>>>>
-- table "gObL_docs" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_docs__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_docs__gobl_rebuild";
CREATE TABLE "gObL_docs__gobl_rebuild" (
"doc_id" integer PRIMARY KEY AUTOINCREMENT,
"doc_payload" varchar(65535) NOT NULL
);



INSERT INTO "gObL_docs__gobl_rebuild" ("doc_id" , "doc_payload") SELECT "doc_id" , "doc_payload" FROM "gObL_docs";
DROP TABLE "gObL_docs";
ALTER TABLE "gObL_docs__gobl_rebuild" RENAME TO "gObL_docs";