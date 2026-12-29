CREATE TABLE "users" ("id" integer primary key autoincrement not null, "name" varchar not null, "email" varchar not null, "active" tinyint(1) not null default '1', "created_at" datetime default CURRENT_TIMESTAMP);
CREATE UNIQUE INDEX "users_email_unique" on "users" ("email");
CREATE TABLE "posts" ("id" integer primary key autoincrement not null, "user_id" integer not null, "status" varchar check ("status" in ('draft', 'it''s live')) not null default 'draft', "body" text, "price" numeric not null, "double_price" numeric as ("price" * 2), "total" integer as (price + 1) stored not null, "note" varchar collate 'nocase', foreign key("user_id") references "users"("id") on delete cascade);
CREATE INDEX "posts_user_id_index" on "posts" ("user_id");
