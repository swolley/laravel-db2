# laravel-db2
[![Latest Stable Version](https://poser.pugx.org/easi-power/laravel-db2/v/stable)](https://packagist.org/packages/easi-power/laravel-db2)
[![Total Downloads](https://poser.pugx.org/easi-power/laravel-db2/downloads)](https://packagist.org/packages/easi-power/laravel-db2)
[![Latest Unstable Version](https://poser.pugx.org/easi-power/laravel-db2/v/unstable)](https://packagist.org/packages/easi-power/laravel-db2)
[![License](https://poser.pugx.org/easi-power/laravel-db2/license)](https://packagist.org/packages/easi-power/laravel-db2)

laravel-db2 is a simple DB2 service provider for Laravel.
It provides DB2 Connection by extending the Illuminate Database component of the laravel framework.

---

- [Installation](#installation)
- [Configuration](#configuration)
- [Usage](#usage)

## Installation
Add laravel-db2 to your composer.json file:
```
"require": {
    "easi-power/laravel-db2": "^8.0"
}
```
Use [composer](https://getcomposer.org) to install this package.
```
$ composer update
```

### Database Configuration
There are two ways to configure laravel-db2. You can choose the most convenient way for you. You can put your DB2 credentials into ``config/database.php`` (option 1) file or use package config file which you can generate through command line by artisan (option 2).

Please check appropriate specific DSN parameters for your connection.
For instance here are the ODBC keywords for IBMi
https://www.ibm.com/support/knowledgecenter/fr/ssw_ibm_i_74/rzaik/connectkeywords.htm

If you encounter issues with char fields containing characters outside the invariant character set (for example: "ü") in PHP applications using the UTF8 locale the workaround to prevent the extra garbage data is to set the following connection string keyword: ``DEBUG = 65536``

#### Option 1: Configure DB2 using ``config/database.php`` file
Simply add this code at the end of your ``config/database.php`` file:

```php
    /*
    |--------------------------------------------------------------------------
    | DB2 Databases
    |--------------------------------------------------------------------------
    */

    'ibmi' => [
        'driver' => 'db2_ibmi_odbc',
        // or 'db2_ibmi_ibm' / 'db2_zos_odbc' / 'db2_expressc_odbc
        'driverName' => '{IBM i Access ODBC Driver}',
        // or '{iSeries Access ODBC Driver}' / '{IBM i Access ODBC Driver 64-bit}'
        'host' => 'server',
        'username' => '',
        'password' => '',
        'database' => 'WRKRDBDIRE entry',
        'prefix' => '',
        'schema' => 'default schema',
        // Quote Db2 reserved words (e.g. position, type) upper-cased, leaving other names bare.
        // Default false keeps identifiers unquoted.
        'quote_reserved_words' => false,
        'port' => 50000,
        'date_format' => 'Y-m-d H:i:s',
        // or 'Y-m-d H:i:s.u' / 'Y-m-d-H.i.s.u'...
        // Used to confirm strings to UTF-8
        'from_encoding' => null, // "latin5"
        // Wrap migrations in a transaction (default false). Needs journaled tables
        // and a commit mode other than *NONE on IBM i.
        'schema_transactions' => false,
        // CCSID new char, varchar, text (clob), enum and set columns are created with
        // (default null: the system default). 1208 means UTF-8. Lengths stay in bytes, so a
        // multi-byte character takes more than one. Unlike the CCSID ODBC keyword below,
        // which sets the client's encoding, this one is written into the column definition.
        'ccsid' => null,
        // Can be used to overwrite the default result processor. E.g. My\Custom\DB2Processor::class
        // If you leave this empty the default processor wil be used. 
        'odbc_keywords' => [
            'SIGNON' => 3,
            'SSL' => 0,
            'CommitMode' => 2,
            'ConnectionType' => 0,
            'DefaultLibraries' => '',
            'Naming' => 0,
            'UNICODESQL' => 0,
            'DateFormat' => 5,
            'DateSeperator' => 0,
            'Decimal' => 0,
            'TimeFormat' => 0,
            'TimeSeparator' => 0,
            'TimestampFormat' => 0,
            'ConvertDateTimeToChar' => 0,
            'BLOCKFETCH' => 1,
            'BlockSizeKB' => 32,
            'AllowDataCompression' => 1,
            'CONCURRENCY' => 0,
            'LAZYCLOSE' => 0,
            'MaxFieldLength' => 15360,
            'PREFETCH' => 0,
            'QUERYTIMEOUT' => 1,
            'DefaultPkgLibrary' => 'QGPL',
            'DefaultPackage' => 'A /DEFAULT(IBM),2,0,1,0',
            'ExtendedDynamic' => 0,
            'QAQQINILibrary' => '',
            'SQDIAGCODE' => '',
            'LANGUAGEID' => 'ENU',
            'SORTTABLE' => '',
            'SortSequence' => 0,
            'SORTWEIGHT' => 0,
            'AllowUnsupportedChar' => 0,
            'CCSID' => 819,
            'GRAPHIC' => 0,
            'ForceTranslation' => 0,
            'ALLOWPROCCALLS' => 0,
            'DB2SQLSTATES' => 0,
            'DEBUG' => 0,
            'TRUEAUTOCOMMIT' => 0,
            'CATALOGOPTIONS' => 3,
            'LibraryView' => 0,
            'ODBCRemarks' => 0,
            'SEARCHPATTERN' => 1,
            'TranslationDLL' => '',
            'TranslationOption' => 0,
            'MAXTRACESIZE' => 0,
            'MultipleTraceFiles' => 1,
            'TRACE' => 0,
            'TRACEFILENAME' => '',
            'ExtendedColInfo' => 0,
        ],
        'options' => [
            PDO::ATTR_CASE => PDO::CASE_LOWER,
            PDO::ATTR_PERSISTENT => false
        ]
        + (defined('PDO::I5_ATTR_DBC_SYS_NAMING') ? [PDO::I5_ATTI5_ATTR_DBC_SYS_NAMINGR_COMMIT => false] : [])
        + (defined('PDO::I5_ATTR_COMMIT') ? [PDO::I5_ATTR_COMMIT => PDO::I5_TXN_NO_COMMIT] : [])
        + (defined('PDO::I5_ATTR_JOB_SORT') ? [PDO::I5_ATTR_JOB_SORT => false] : [])
        + (defined('PDO::I5_ATTR_DBC_LIBL') ? [PDO::I5_ATTR_DBC_LIBL => ''] : [])
        + (defined('PDO::I5_ATTR_DBC_CURLIB') ? [PDO::I5_ATTR_DBC_CURLIB => ''] : [])
    ],

```
driver setting can be:
- 'db2_ibmi_odbc' for IBMi ODBC connection
- 'db2_ibmi_ibm' for IBMi PDO_IBM connection
- 'db2_zos_odbc' for zOS ODBC connection
- 'db2_expressc_odbc' for Db2 LUW (Express-C and licensed editions) through the IBM Data Server Driver
  (`driverName` is the path to `libdb2.so` or the driver name; `host`/`port` build a `HOSTNAME`/`PORT`/`PROTOCOL=TCPIP` DSN, and without `port` `database` is a catalogued alias)

Then if driver is 'db2_*_odbc', database must be set to ODBC connection name.
if driver is 'db2_ibmi_ibm', database must be set to IBMi database name (WRKRDBDIRE).

#### Option 2: Configure DB2 using package config file

Run on the command line from the root of your project:

```
$ php artisan vendor:publish
```

Set your laravel-db2 credentials in ``config/db2.php``
the same way as above

#### Connections declared at runtime
The drivers are registered by driver name, not by connection name, so a connection with a Db2 driver resolves whatever
its name and whenever it is added to ``database.connections`` (for example a copy of a configured connection under a
new name), and through ``DB::connectUsing()`` and ``DB::build()`` as well. Its options, ``schema`` and
``from_encoding`` are read from its own configuration, as for a configured one.

### Db2 LUW (`db2_expressc_odbc`)

Use the driver name `db2_expressc_odbc` for Db2 LUW. IBM i keeps `db2_ibmi_odbc` and `db2_ibmi_ibm`.

- Transport: use `pdo_odbc` built with PHP's own `ibm-db2` flavour against IBM's Data Server Driver for ODBC and CLI
  (`./configure --with-pdo-odbc=ibm-db2,<clidriver dir>`; GCC 14+ needs `CFLAGS=-Wno-int-conversion`).
  Through unixODBC, the public driver's `libdb2.so` is built without `ODBC64` (4-byte `SQLLEN`) and returns corrupt
  lengths for NULL strings. `pdo_ibm` 1.7.1 returns LOBs as lazy streams that read empty or crash after `fetchAll()`.
- `truncate`: compiles to `truncate table <table> immediate`, because LUW refuses the plain form. The statement must be
  the first one of its unit of work, otherwise Db2 fails with `SQL0428N` (SQLSTATE `25001`), so do not call it inside
  a transaction that has already run other statements.
- Generated columns: `storedAs()` compiles to `generated always as (<expression>)`. `virtualAs()` throws a
  `LogicException`, because LUW has no virtual generated columns.
- CLI warnings: the DSN carries `IgnoreWarnings=1`, because `pdo_odbc` raises every CLI warning as an exception
  (SQLSTATE `01003` comes back from any `max()` or `sum()` over a nullable column). Set `'odbc_keywords' =>
  ['IgnoreWarnings' => 0]` to get them back.
- Adding a NOT NULL column without a default: LUW refuses it even on an empty table (`SQL0193N`), so the column is
  added `with default`, which fills existing rows with the default of the type, and the default is dropped again.
- Dropping a column: LUW leaves the table reorg-pending after `alter table ... drop <column>`, and refuses inserts,
  deletes, new indexes and most other access to it (`SQL0668N` reason code 7) until it is reorganised. `dropColumn()`
  (and `dropTimestamps()`, `dropSoftDeletes()` and the like) is followed by
  `CALL SYSPROC.ADMIN_CMD('REORG TABLE <table>')`, the table named as the alter names it, so an unqualified table is
  reorganised in the current schema. Consecutive drops of one blueprint share one REORG, after the last of them, and
  so do the indexes dropped between them, since LUW drops an index of a reorg-pending table; a command of another
  kind after a drop runs on the reorganised table. `ADMIN_CMD` commits the open unit of work before
  the REORG, so a drop column is not rolled back with the statements before it, inside a migration transaction or not,
  and the user needs the authority to reorganise the table. IBM i and z/OS keep the single `alter table`. The other
  alters the schema grammar emits on LUW (adding columns, keys, indexes and foreign keys, dropping them, dropping a
  default) leave no REORG pending; a hand-written `alter column ... set not null` or `drop not null` does, and needs
  its own REORG.
- Unique keys: LUW refuses a unique constraint over a nullable column (`SQL0542N`). When the blueprint declares a key
  column nullable, `unique()` compiles to `create unique index ... exclude null keys`: LUW counts nulls as equal values
  in a unique index, and the clause leaves out the rows whose key is all null, so a single nullable column takes any
  number of nulls, while a null beside a value is still compared. Otherwise the key stays a constraint, which is what a
  foreign key can reference. `dropUnique()` drops whichever of the two exists.
- Timestamps: `timestamp()` and `dateTime()` compile to `timestamp(<precision>)`, 0 unless the blueprint asks for more,
  because a bare TIMESTAMP is TIMESTAMP(6) on LUW: a `current timestamp` default would store microseconds while the
  values Laravel binds stop at the second, so a row written a moment ago would compare as later than `now()`.
- JSON paths: keys are written bare (`'lax $.meta.items[0]'`), because LUW reads a double-quoted key as a name that
  includes the quotes and finds no member. A key that a bare member name cannot hold (whitespace, a dot, a quote, a
  bracket, `$`) keeps its quotes and cannot be addressed on LUW. `whereJsonContains()` and `whereJsonLength()` compile to
  a JSON_TABLE that LUW does not accept yet (it requires `strict` paths and an ON ERROR clause).
- `nullOnDelete()` foreign keys: LUW refuses some ON DELETE SET NULL keys that the other servers accept, with SQLSTATE
  `42915`: a self-referencing key on a table that another table's delete cascades into (`SQL20255N`), or a key that
  closes a delete cycle (`SQL20254N`). The schema builder tries the real key first; when LUW refuses it with `42915`,
  it creates the key `on delete no action not enforced` plus three AFTER triggers named after it (`<key>_SN_DEL`,
  `<key>_SN_INS`, `<key>_SN_UPD`; a key name too long for them is cut and given a hash): deleting a parent row sets its
  children's key to null, and inserting or updating a child whose key has no parent row fails the statement with
  SQLSTATE `7F503` (Db2 does not let a trigger signal the `23503` of an enforced key). A key LUW accepts stays a real
  one, and IBM i and z/OS are untouched. `dropForeign()` drops the triggers with the key, and `dropAllTables()` drops
  every trigger. Limits: integrity is checked by triggers, so it is not race-proof as an enforced key is (two
  transactions can still leave an orphan); updating a parent's key is not checked; the catalog and
  `Schema::getForeignKeys()` report the key as declared, NOT ENFORCED with NO ACTION; and dropping the table on one
  side of an emulated key between two tables, without `dropForeign()` first, leaves the trigger on the other side
  inoperative until the key is created again.

### Queue Configuration
Simply set database connection driver value to ``'db2_odbc'`` in ``config/queue.php`` file:


### OpenVMS RMS gateway

The `vms_rms_gateway` driver reads and writes OpenVMS RMS indexed files through a COBOL gateway on
the VMS node instead of SQL. Configuration and the wire protocol: [docs/vms-rms-gateway.md](docs/vms-rms-gateway.md).

## Usage

Consult the [Laravel framework documentation](https://laravel.com/docs).

## Credits

The IBM i schema introspection (`Schema::getTables()`, `getViews()`, `getColumns()`, `getIndexes()`,
`getForeignKeys()`) reads the `QSYS2` catalog. Its queries are adapted from
[emkcloud/laravel-iseries-db2](https://github.com/emkcloud/laravel-iseries-db2), which is MIT licensed:

> Copyright (c) 2025 Massimo Della Rovere
>
> Permission is hereby granted, free of charge, to any person obtaining a copy of this software and
> associated documentation files (the "Software"), to deal in the Software without restriction,
> including without limitation the rights to use, copy, modify, merge, publish, distribute,
> sublicense, and/or sell copies of the Software, and to permit persons to whom the Software is
> furnished to do so, subject to the following conditions:
>
> The above copyright notice and this permission notice shall be included in all copies or
> substantial portions of the Software.
>
> THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT
> NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND
> NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM,
> DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT
> OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
