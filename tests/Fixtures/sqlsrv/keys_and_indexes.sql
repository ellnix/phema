create table authors (
    id int identity(1, 1) not null constraint authors_are_numbered primary key,
    handle nvarchar(40) not null constraint one_handle unique,
    born_in nvarchar(40) null,
    home geography null
);
create index authors_by_origin on authors (born_in, handle);
create unique nonclustered index authors_origin_handle on authors (handle, born_in);
create spatial index authors_by_home on authors (home);

create table books (
    author_id int not null,
    number int identity not null,
    editor_id int null,
    status nvarchar(255) not null constraint only_these check (status in (N'draft', N'it''s out')) default N'draft',
    constraint books_key primary key (author_id, number),
    constraint written_by foreign key (author_id) references authors on delete cascade on update cascade,
    constraint edited_by foreign key (editor_id) references authors (id)
);

create table reviews (
    book_author int null,
    book_number int null,
    constraint about_a_book foreign key (book_author, book_number) references books (author_id, number) on delete set null
);
alter table reviews with nocheck add constraint by_handle foreign key (book_author) references authors (id);
