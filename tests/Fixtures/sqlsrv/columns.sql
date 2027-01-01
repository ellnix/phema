-- Written by hand, not by Laravel: other spellings of what the builder creates.
create table columns_of_all_types (
    id numeric(18, 0) not null,
    flag bit,
    tiny tinyint,
    single float(10),
    twice double precision,
    exact dec(9, 2),
    label national character varying(40),
    letter national character(1),
    notes nvarchar(max) collate Latin1_General_BIN2,
    born date,
    seen datetime,
    stamped datetime2,
    zoned datetimeoffset(2),
    ring time,
    fixed binary(8),
    loose varbinary(8000),
    heap varbinary(max),
    external_id uniqueidentifier default newsequentialid(),
    total as (tiny + 1),
    shout as (upper(label)) persisted
);
