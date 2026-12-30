-- problem: index:t.partial
-- problem: index:t.expression
-- problem: index:t.jsonpath
-- problem: index:t.backwards
-- problem: index:t.covering
-- problem: index:t.opclass
-- problem: index:t.inet_gist
-- problem: index:t.search_gist
-- problem: index:t.collated
-- problem: index:t.filled
-- problem: primary:u
create table t (a int, b int, name text, doc jsonb, ip inet);
create index partial on t (a) where a > 0;
create index expression on t (lower(name));
create index jsonpath on t using gin (jsonb_path_query_array(doc, '$.*'::jsonpath));
create index backwards on t (a desc);
create unique index covering on t (a) include (b);
create index opclass on t (name text_pattern_ops);
create index inet_gist on t using gist (ip inet_ops);
create index search_gist on t using gist (to_tsvector('english', name));
create index collated on t (name collate "C");
create index filled on t (b) with (fillfactor = 70);
create table u (a int, b int, primary key (a) include (b));
