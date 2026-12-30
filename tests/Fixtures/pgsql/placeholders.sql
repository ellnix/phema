-- What PDO could take for a parameter, in every place that holds text. Before PHP 8.4 its
-- parser also reads a backslash as an escape, which shifts where it thinks a string ends.
create table "t\" (
    "a:x" text default '? :x ??',
    "b?" text default '? :x ?? \',
    "c\" text default 'after c \ ? :y',
    "d??:z" text default 'x\',
    e text default 'it''s ? \',
    f varchar(255) check (f in ('?', ':x', '??', 'it''s ? :x')),
    g text generated always as (upper(e || 'g ? :x ?? \')) stored
);
comment on table "t\" is 'table\'' ? :x ??';
comment on column "t\"."a:x" is 'x\'' ? :x ??';
comment on column "t\"."b?" is '? :x ?? \';
create index "i?:x\" on "t\" ("a:x");
create table "u??:v" (
    "k\" integer primary key,
    "q\" text default '? :x',
    constraint "w\ ?" unique ("q\")
);
create table "also??:fine" (a text default '? :x');
