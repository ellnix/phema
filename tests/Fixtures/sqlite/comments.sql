create table t ( -- conflict
    /* deferrable */ a integer /* check (a) */ not null, -- match
    b -- strict
      text /* without rowid ** / */ default ('x' -- c
    ),
    c integer default 0x1F, e integer default 1_000, d integer default (1) /* on conflict replace */
);
