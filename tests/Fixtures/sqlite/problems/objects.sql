-- problem: view:report
-- problem: trigger:posts.touch
-- problem: trigger:on_view
-- A virtual table has columns without a type; ignoring the table drops those problems too.
-- problem: column:search.body
-- problem: column:search.search
-- problem: column:search.rank
-- problem: table:search
create table posts (id integer primary key autoincrement not null, title varchar not null);
create view report as select * from posts;
create trigger touch after insert on posts begin select 1; end;
create trigger on_view instead of insert on report begin select 1; end;
create virtual table search using fts5(body);
