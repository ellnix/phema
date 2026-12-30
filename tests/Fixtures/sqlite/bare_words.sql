-- SQLite takes a quoted or bare word for a string only where it stands alone after DEFAULT.
create table words (double_quoted text default "abc", bare text default abc, ticked text default `abc`, bracketed text default [abc], y integer);
