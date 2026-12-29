-- Keywords inside names, literals and comments mean nothing.
create table "check" (
    "strict" integer not null, -- deferrable
    "on conflict" varchar not null default 'on conflict replace, check (1)', /* without rowid */
    [without rowid] text default 'match',
    total integer generated always as (length("on conflict") + 1) virtual,
    made integer default (cast(strftime('%Y', 'now') as integer)),
    lower_case datetime default current_timestamp,
    yes tinyint(1) not null default true
);
