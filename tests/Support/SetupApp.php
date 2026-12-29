<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Database\Query\Builder as Query;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Laravel\Prompts\Prompt;

use function Pest\Laravel\artisan;

/**
 * An application for the setup commands: its own database path with one pending
 * migration, a schema file, and databases to run against.
 */
final class SetupApp
{
    public const PENDING = '2024_02_01_000000_create_later_table';

    /** @var list<TestDatabase> */
    private array $databases = [];

    private readonly string $path;

    private function __construct(public readonly string $engine)
    {
        $this->path = sys_get_temp_dir().'/'.Engines::databaseName().'_app';
        $files = new Filesystem;
        $files->deleteDirectory($this->path);
        $files->ensureDirectoryExists($this->path.'/migrations');
        $files->put($this->path.'/migrations/'.self::PENDING.'.php', <<<'PHP'
            <?php

            return new class extends Illuminate\Database\Migrations\Migration
            {
                public function up(): void
                {
                    Illuminate\Support\Facades\Schema::create('later', function ($table) {
                        $table->increments('id');
                    });
                }
            };
            PHP);

        app()->useDatabasePath($this->path);
        config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);
    }

    /**
     * @param  callable(self): void  $test
     */
    public static function run(string $engine, callable $test): void
    {
        $app = new self($engine);

        try {
            $test($app);
        } finally {
            (new Filesystem)->deleteDirectory($app->path);
            TestDatabase::dropAll($app->databases);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function database(string $which = 'a', array $settings = []): TestDatabase
    {
        return $this->databases[] = TestDatabase::fresh($this->engine, $which, $settings);
    }

    public function default(TestDatabase $database): void
    {
        DB::setDefaultConnection($database->connection);
    }

    /**
     * Prompts go through the console's questions, which tests can answer, only
     * while Laravel believes it runs tests. Outside "testing" that is forced.
     */
    public static function production(): void
    {
        app()->detectEnvironment(fn (): string => 'production');
        Prompt::fallbackWhen(true);
    }

    /**
     * A command whose questions the test answers.
     */
    public static function artisan(string $command, TestDatabase $database): PendingCommand
    {
        $pending = artisan($command, ['--database' => $database->connection]);
        assert($pending instanceof PendingCommand);

        return $pending;
    }

    public function file(string $name, string $contents): string
    {
        (new Filesystem)->ensureDirectoryExists(dirname("{$this->path}/{$name}"));
        (new Filesystem)->put("{$this->path}/{$name}", $contents);

        return "{$this->path}/{$name}";
    }

    public static function schema(TestDatabase $database): Builder
    {
        return Schema::connection($database->connection);
    }

    public static function table(TestDatabase $database, string $table): Query
    {
        return DB::connection($database->connection)->table($table);
    }

    /**
     * A table with one row that only dropping or rewriting it would lose.
     */
    public static function precious(TestDatabase $database, string $table = 'precious'): void
    {
        self::schema($database)->create($table, function (Blueprint $blueprint): void {
            $blueprint->string('value');
        });
        self::table($database, $table)->insert(['value' => 'keep']);
    }

    /**
     * @return array<string, int> batch by migration name
     */
    public static function batches(TestDatabase $database): array
    {
        $batches = [];

        foreach (self::table($database, 'migrations')->orderBy('batch')->get() as $row) {
            $row = (array) $row;
            assert(is_string($row['migration']) && is_numeric($row['batch']));
            $batches[$row['migration']] = (int) $row['batch'];
        }

        return $batches;
    }
}
