-- >>>>@UP>>>>
-- primary key constraint deleted
ALTER TABLE "gObL_currencies" DROP CONSTRAINT pk_gObL_currencies;
-- table deleted
DROP TABLE "gObL_transactions";
-- column deleted
ALTER TABLE "gObL_clients" DROP "client_first_name";
-- column deleted
ALTER TABLE "gObL_clients" DROP "client_last_name";
-- column prefix changed from "ccy" to "currency"
ALTER TABLE "gObL_currencies" RENAME COLUMN "ccy_code" TO "currency_code";
-- column prefix changed from "ccy" to "currency"
ALTER TABLE "gObL_currencies" RENAME COLUMN "ccy_name" TO "currency_name";
-- column prefix changed from "ccy" to "currency"
ALTER TABLE "gObL_currencies" RENAME COLUMN "ccy_symbol" TO "currency_symbol";
-- column prefix changed from "ccy" to "currency"
ALTER TABLE "gObL_currencies" RENAME COLUMN "ccy_data" TO "currency_data";
-- column prefix changed from "ccy" to "currency"
ALTER TABLE "gObL_currencies" RENAME COLUMN "ccy_created_at" TO "currency_created_at";
-- column prefix changed from "ccy" to "currency"
ALTER TABLE "gObL_currencies" RENAME COLUMN "ccy_updated_at" TO "currency_updated_at";
-- column prefix changed from "ccy" to "currency"
ALTER TABLE "gObL_currencies" RENAME COLUMN "ccy_valid" TO "currency_valid";
-- column added
ALTER TABLE "gObL_clients" ADD "client_name" varchar(60) NOT NULL;
-- table added
--
-- Table structure for table "gObL_orders"
--
DROP TABLE IF EXISTS "gObL_orders";
CREATE TABLE "gObL_orders" (
"order_id" integer PRIMARY KEY AUTOINCREMENT,
"order_data" text NOT NULL,
"order_created_at" integer NOT NULL,
"order_updated_at" integer NULL DEFAULT NULL,
"order_valid" integer NOT NULL DEFAULT '1'
);



-- unique key constraint added
CREATE UNIQUE INDEX "uc_gObL_accounts_f9913917ef012372103dd1a027b2cd6a" ON "gObL_accounts" ("account_client_id" , "account_currency_code");
-- unique key constraint added
CREATE UNIQUE INDEX "uc_gObL_currencies_c13367945d5d4c91047b3b50234aa7ab" ON "gObL_currencies" ("currency_code");
-- table "gObL_accounts" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_accounts__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_accounts__gobl_rebuild";
CREATE TABLE "gObL_accounts__gobl_rebuild" (
"account_id" integer PRIMARY KEY AUTOINCREMENT,
"account_client_id" integer NOT NULL,
"account_label" varchar(60) NOT NULL,
"account_balance" numeric NOT NULL DEFAULT '0',
"account_currency_code" varchar(30) NOT NULL,
"account_data" text NOT NULL,
"account_created_at" integer NOT NULL,
"account_updated_at" integer NULL DEFAULT NULL,
"account_valid" integer NOT NULL DEFAULT '1',
CONSTRAINT fk_gObL_accounts_gObL_clients FOREIGN KEY ("account_client_id") REFERENCES "gObL_clients" ("client_id") ON UPDATE NO ACTION ON DELETE NO ACTION,
CONSTRAINT fk_gObL_accounts_gObL_currencies FOREIGN KEY ("account_currency_code") REFERENCES "gObL_currencies" ("currency_code") ON UPDATE NO ACTION ON DELETE NO ACTION
);



INSERT INTO "gObL_accounts__gobl_rebuild" ("account_id" , "account_client_id" , "account_label" , "account_balance" , "account_currency_code" , "account_data" , "account_created_at" , "account_updated_at" , "account_valid") SELECT "account_id" , "account_client_id" , "account_label" , "account_balance" , "account_currency_code" , "account_data" , "account_created_at" , "account_updated_at" , "account_valid" FROM "gObL_accounts";
DROP TABLE "gObL_accounts";
ALTER TABLE "gObL_accounts__gobl_rebuild" RENAME TO "gObL_accounts";
CREATE UNIQUE INDEX "uc_gObL_accounts_f9913917ef012372103dd1a027b2cd6a" ON "gObL_accounts" ("account_client_id" , "account_currency_code");
-- table "gObL_clients" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_clients__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_clients__gobl_rebuild";
CREATE TABLE "gObL_clients__gobl_rebuild" (
"client_id" integer PRIMARY KEY AUTOINCREMENT,
"client_given_name" varchar(60) NOT NULL,
"client_name" varchar(60) NOT NULL,
"client_gender" varchar(60) NOT NULL,
"client_data" text NOT NULL,
"client_created_at" integer NOT NULL,
"client_updated_at" integer NULL DEFAULT NULL,
"client_valid" integer NOT NULL DEFAULT '1'
);



INSERT INTO "gObL_clients__gobl_rebuild" ("client_id" , "client_given_name" , "client_name" , "client_gender" , "client_data" , "client_created_at" , "client_updated_at" , "client_valid") SELECT "client_id" , "client_given_name" , "client_name" , "client_gender" , "client_data" , "client_created_at" , "client_updated_at" , "client_valid" FROM "gObL_clients";
DROP TABLE "gObL_clients";
ALTER TABLE "gObL_clients__gobl_rebuild" RENAME TO "gObL_clients";
-- table "gObL_currencies" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_currencies__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_currencies__gobl_rebuild";
CREATE TABLE "gObL_currencies__gobl_rebuild" (
"currency_code" varchar(30) NOT NULL,
"currency_name" varchar(60) NOT NULL,
"currency_symbol" varchar(6) NOT NULL,
"currency_data" text NOT NULL,
"currency_created_at" integer NOT NULL,
"currency_updated_at" integer NULL DEFAULT NULL,
"currency_valid" integer NOT NULL DEFAULT '1'
);



INSERT INTO "gObL_currencies__gobl_rebuild" ("currency_code" , "currency_name" , "currency_symbol" , "currency_data" , "currency_created_at" , "currency_updated_at" , "currency_valid") SELECT "currency_code" , "currency_name" , "currency_symbol" , "currency_data" , "currency_created_at" , "currency_updated_at" , "currency_valid" FROM "gObL_currencies";
DROP TABLE "gObL_currencies";
ALTER TABLE "gObL_currencies__gobl_rebuild" RENAME TO "gObL_currencies";
CREATE UNIQUE INDEX "uc_gObL_currencies_c13367945d5d4c91047b3b50234aa7ab" ON "gObL_currencies" ("currency_code");

-- >>>>@DOWN>>>>
-- unique key constraint deleted
DROP INDEX "uc_gObL_accounts_f9913917ef012372103dd1a027b2cd6a";
-- unique key constraint deleted
DROP INDEX "uc_gObL_currencies_c13367945d5d4c91047b3b50234aa7ab";
-- table deleted
DROP TABLE "gObL_orders";
-- column deleted
ALTER TABLE "gObL_clients" DROP "client_name";
-- column prefix changed from "currency" to "ccy"
ALTER TABLE "gObL_currencies" RENAME COLUMN "currency_code" TO "ccy_code";
-- column prefix changed from "currency" to "ccy"
ALTER TABLE "gObL_currencies" RENAME COLUMN "currency_name" TO "ccy_name";
-- column prefix changed from "currency" to "ccy"
ALTER TABLE "gObL_currencies" RENAME COLUMN "currency_symbol" TO "ccy_symbol";
-- column prefix changed from "currency" to "ccy"
ALTER TABLE "gObL_currencies" RENAME COLUMN "currency_data" TO "ccy_data";
-- column prefix changed from "currency" to "ccy"
ALTER TABLE "gObL_currencies" RENAME COLUMN "currency_created_at" TO "ccy_created_at";
-- column prefix changed from "currency" to "ccy"
ALTER TABLE "gObL_currencies" RENAME COLUMN "currency_updated_at" TO "ccy_updated_at";
-- column prefix changed from "currency" to "ccy"
ALTER TABLE "gObL_currencies" RENAME COLUMN "currency_valid" TO "ccy_valid";
-- column added
ALTER TABLE "gObL_clients" ADD "client_first_name" varchar(60) NOT NULL;
-- column added
ALTER TABLE "gObL_clients" ADD "client_last_name" varchar(60) NOT NULL;
-- table added
--
-- Table structure for table "gObL_transactions"
--
DROP TABLE IF EXISTS "gObL_transactions";
CREATE TABLE "gObL_transactions" (
"transaction_id" integer PRIMARY KEY AUTOINCREMENT,
"transaction_account_id" integer NOT NULL,
"transaction_reference" varchar(128) NOT NULL,
"transaction_source" varchar(60) NOT NULL,
"transaction_type" varchar(60) NOT NULL,
"transaction_state" varchar(60) NOT NULL,
"transaction_amount" numeric NOT NULL DEFAULT '0',
"transaction_currency_code" varchar(30) NOT NULL,
"transaction_date" integer NOT NULL,
"transaction_data" text NOT NULL,
"transaction_created_at" integer NOT NULL,
"transaction_updated_at" integer NOT NULL,
"transaction_valid" integer NOT NULL DEFAULT '1',
CONSTRAINT fk_gObL_transactions_gObL_accounts FOREIGN KEY ("transaction_account_id") REFERENCES "gObL_accounts" ("account_id") ON UPDATE NO ACTION ON DELETE NO ACTION
);



-- primary key constraint added
ALTER TABLE "gObL_currencies" ADD CONSTRAINT pk_gObL_currencies PRIMARY KEY ("ccy_code");
-- table "gObL_transactions" was added.
CREATE UNIQUE INDEX "uc_gObL_transactions_b8af13ea9c8fe890c9979a1fa8dbde22" ON "gObL_transactions" ("transaction_reference");
-- table "gObL_accounts" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_accounts__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_accounts__gobl_rebuild";
CREATE TABLE "gObL_accounts__gobl_rebuild" (
"account_id" integer PRIMARY KEY AUTOINCREMENT,
"account_client_id" integer NOT NULL,
"account_label" varchar(60) NOT NULL,
"account_balance" numeric NOT NULL DEFAULT '0',
"account_currency_code" varchar(30) NOT NULL,
"account_data" text NOT NULL,
"account_created_at" integer NOT NULL,
"account_updated_at" integer NOT NULL,
"account_valid" integer NOT NULL DEFAULT '1',
CONSTRAINT fk_gObL_accounts_gObL_clients FOREIGN KEY ("account_client_id") REFERENCES "gObL_clients" ("client_id") ON UPDATE NO ACTION ON DELETE NO ACTION,
CONSTRAINT fk_gObL_accounts_gObL_currencies FOREIGN KEY ("account_currency_code") REFERENCES "gObL_currencies" ("ccy_code") ON UPDATE NO ACTION ON DELETE NO ACTION
);



INSERT INTO "gObL_accounts__gobl_rebuild" ("account_id" , "account_client_id" , "account_label" , "account_balance" , "account_currency_code" , "account_data" , "account_created_at" , "account_updated_at" , "account_valid") SELECT "account_id" , "account_client_id" , "account_label" , "account_balance" , "account_currency_code" , "account_data" , "account_created_at" , "account_updated_at" , "account_valid" FROM "gObL_accounts";
DROP TABLE "gObL_accounts";
ALTER TABLE "gObL_accounts__gobl_rebuild" RENAME TO "gObL_accounts";
-- table "gObL_clients" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_clients__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_clients__gobl_rebuild";
CREATE TABLE "gObL_clients__gobl_rebuild" (
"client_id" integer PRIMARY KEY AUTOINCREMENT,
"client_first_name" varchar(60) NOT NULL,
"client_last_name" varchar(60) NOT NULL,
"client_given_name" varchar(60) NOT NULL,
"client_gender" varchar(60) NOT NULL,
"client_data" text NOT NULL,
"client_created_at" integer NOT NULL,
"client_updated_at" integer NOT NULL,
"client_valid" integer NOT NULL DEFAULT '1'
);



INSERT INTO "gObL_clients__gobl_rebuild" ("client_id" , "client_first_name" , "client_last_name" , "client_given_name" , "client_gender" , "client_data" , "client_created_at" , "client_updated_at" , "client_valid") SELECT "client_id" , "client_first_name" , "client_last_name" , "client_given_name" , "client_gender" , "client_data" , "client_created_at" , "client_updated_at" , "client_valid" FROM "gObL_clients";
DROP TABLE "gObL_clients";
ALTER TABLE "gObL_clients__gobl_rebuild" RENAME TO "gObL_clients";
-- table "gObL_currencies" rebuilt: SQLite changes a foreign key or a column only so.
PRAGMA foreign_keys = OFF;
--
-- Table structure for table "gObL_currencies__gobl_rebuild"
--
DROP TABLE IF EXISTS "gObL_currencies__gobl_rebuild";
CREATE TABLE "gObL_currencies__gobl_rebuild" (
"ccy_code" varchar(30) NOT NULL,
"ccy_name" varchar(60) NOT NULL,
"ccy_symbol" varchar(6) NOT NULL,
"ccy_data" text NOT NULL,
"ccy_created_at" integer NOT NULL,
"ccy_updated_at" integer NOT NULL,
"ccy_valid" integer NOT NULL DEFAULT '1',

--
-- Primary key constraints definition for table "gObL_currencies"
--
CONSTRAINT pk_gObL_currencies PRIMARY KEY ("ccy_code")
);



INSERT INTO "gObL_currencies__gobl_rebuild" ("ccy_code" , "ccy_name" , "ccy_symbol" , "ccy_data" , "ccy_created_at" , "ccy_updated_at" , "ccy_valid") SELECT "ccy_code" , "ccy_name" , "ccy_symbol" , "ccy_data" , "ccy_created_at" , "ccy_updated_at" , "ccy_valid" FROM "gObL_currencies";
DROP TABLE "gObL_currencies";
ALTER TABLE "gObL_currencies__gobl_rebuild" RENAME TO "gObL_currencies";