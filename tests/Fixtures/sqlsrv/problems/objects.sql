-- problem: column:t.code
-- problem: column:t.price
-- The inspector names the alias type, and the type map does not know it either.
-- problem: column:t.tag
-- problem: column:t.tag
-- problem: check:t.1
-- problem: index:t.covering
-- problem: option:t.comment
-- problem: trigger:t.touched
-- problem: type:label
-- problem: view:looked_at
create type dbo.label from nvarchar(20);
GO
create table t (
    id int primary key,
    code varchar(10),
    price money,
    tag dbo.label,
    size int check (size > 0)
);
create index covering on t (size) include (code);
exec sp_addextendedproperty N'MS_Description', N'a table', N'SCHEMA', N'dbo', N'TABLE', N't';
GO
create trigger touched on t after update as select 1;
GO
create view looked_at as select id from t;
