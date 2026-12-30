-- What PDO's parser could take for a parameter, and the backslashes that mislead it before PHP 8.4.
create table "t\" (
    "a:x" text default '? :x ??',
    "b?" text default '? :x ?? \',
    "c\" text default 'after c \ ? :y',
    "d??:z" text default 'x\',
    e varchar check ("e" in ('?', ':x', '??', 'it''s ? :x'))
);
create index "i?:x\" on "t\" ("a:x");
create table "u??:v\" ("k\" integer, "q\" text default '? :x');
create table "u?:v\" (other integer);
