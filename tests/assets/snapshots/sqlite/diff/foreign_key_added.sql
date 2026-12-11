-- >>>>@UP>>>>
-- table "gObL_products" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_products__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_products__gobl_rebuild";
CREATE TABLE "gObL_products__gobl_rebuild" (
"product_id" integer PRIMARY KEY AUTOINCREMENT,
"product_name" text NOT NULL,
"product_category_id" integer NOT NULL,
CONSTRAINT fk_gObL_products_gObL_categories FOREIGN KEY ("product_category_id") REFERENCES "gObL_categories" ("category_id") ON UPDATE NO ACTION ON DELETE NO ACTION
);



INSERT INTO "gObL_products__gobl_rebuild" ("product_id" , "product_name" , "product_category_id") SELECT "product_id" , "product_name" , "product_category_id" FROM "gObL_products";
DROP TABLE "gObL_products";
ALTER TABLE "gObL_products__gobl_rebuild" RENAME TO "gObL_products";

-- >>>>@DOWN>>>>
-- table "gObL_products" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_products__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_products__gobl_rebuild";
CREATE TABLE "gObL_products__gobl_rebuild" (
"product_id" integer PRIMARY KEY AUTOINCREMENT,
"product_name" text NOT NULL,
"product_category_id" integer NOT NULL
);



INSERT INTO "gObL_products__gobl_rebuild" ("product_id" , "product_name" , "product_category_id") SELECT "product_id" , "product_name" , "product_category_id" FROM "gObL_products";
DROP TABLE "gObL_products";
ALTER TABLE "gObL_products__gobl_rebuild" RENAME TO "gObL_products";