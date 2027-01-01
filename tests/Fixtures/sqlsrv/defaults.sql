create table defaults_of_all_forms (
    a nvarchar(20) not null default N'plain',
    b nvarchar(20) not null default 'it''s',
    c int not null default ((7)),
    d int not null default '7',
    e bit not null default 0,
    f decimal(10, 3) not null default -1.250,
    g datetime2(3) not null default sysdatetime(),
    h date not null default (getdate()),
    i datetimeoffset(7) not null default current_timestamp,
    j int null default null,
    k nvarchar(40) not null default (N'日' + db_name()),
    l float not null default pi()
);
