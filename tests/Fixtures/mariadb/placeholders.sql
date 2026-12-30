-- What PDO's parser could take for a parameter, and the backslashes and quotes that mislead it
-- before PHP 8.4. Every "\\" is one backslash.
create table t (
    k int not null,
    `a:x` varchar(50) default '? :x ??' comment '? :x ??',
    `b?` varchar(50) default '? :x ?? \\' comment '? :x ?? \\',
    `c\` varchar(50) default 'after c \\ ? :y',
    `e'f` varchar(50) default ':x' comment ':y1 \\',
    `g??` varchar(50) default '??:y1',
    h enum(':x', ':y1') default ':y1'
) comment '\\'' ? :x ??';

-- Names that PDO would read as parameters, in the statements the reader builds from them.
create table `u??:v` (`n??:m` varchar(20) default '? :x', `k?` int primary key);
create table `u???` (other int);
