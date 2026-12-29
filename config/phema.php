<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Dumps Enabled
    |--------------------------------------------------------------------------
    |
    | This master switch turns every dump, manual or automatic, into a no-op
    | when disabled. Turn it off in CI or anywhere the schema file must not
    | be written.
    |
    */

    'dumps_enabled' => env('PHEMA_DUMPS_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Auto Dump On Migration
    |--------------------------------------------------------------------------
    |
    | Phema updates the schema file after migrations and refreshes by default
    | in the local environment. Set this to false to disable automatic dumps
    | everywhere.
    |
    */

    'auto_dump_on_migration' => env('PHEMA_AUTO_DUMP_ON_MIGRATION', env('APP_ENV', 'production') === 'local'),

    /*
    |--------------------------------------------------------------------------
    | Schema File
    |--------------------------------------------------------------------------
    |
    | The path where Phema writes the generated PHP schema file. A relative
    | path is resolved from the application base path.
    |
    */

    'schema_file' => env('PHEMA_SCHEMA_FILE', database_path('schema.php')),

    /*
    |--------------------------------------------------------------------------
    | Ignored Objects
    |--------------------------------------------------------------------------
    |
    | Objects matching these keys are left out of the dump and reported.
    | Patterns use Str::is and never read an environment variable.
    |
    */

    'ignore' => [],

];
