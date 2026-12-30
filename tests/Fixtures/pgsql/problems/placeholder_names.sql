-- Laravel puts table names into its catalog queries, and before PHP 8.4 PDO would read these
-- as other names. A backslash alone, or "?" and ":" without one, are harmless.
-- problem: table:u??:v\
-- problem: table:w\:x
create table "u??:v\" ("k\" integer primary key);
create table "u?:v\" (other integer);
-- problem: table:u?:v\
create table "w\:x" (a integer);
create table "plain\" (a integer);
create table "also??:fine" (a integer);
