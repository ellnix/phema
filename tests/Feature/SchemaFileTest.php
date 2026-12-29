<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Phema\Dump\SchemaFile;
use Phema\PhemaSchema;

final class SchemaFileTestFiles
{
    /** @var list<string> */
    private static array $directories = [];

    public static function path(): string
    {
        $name = 'phema-schema-file-'.bin2hex(random_bytes(8));
        $directory = base_path($name);
        self::$directories[] = $directory;
        config()->set('phema.schema_file', $name.'/nested/schema.php');

        return $directory.'/nested/schema.php';
    }

    public static function clean(): void
    {
        $files = new Filesystem;

        foreach (self::$directories as $directory) {
            $files->deleteDirectory($directory);
        }

        self::$directories = [];
    }
}

afterEach(function () {
    SchemaFileTestFiles::clean();
});

test('write resolves a relative path and creates a missing directory', function () {
    $path = SchemaFileTestFiles::path();
    $file = app(SchemaFile::class);

    expect($file->write("<?php return 'schema';\n"))->toBeTrue()
        ->and(file_get_contents($path))->toBe("<?php return 'schema';\n")
        ->and(fileperms($path) & 0777)->toBe(0644);
});

test('write replaces the file atomically', function () {
    $path = SchemaFileTestFiles::path();
    $php = "<?php return 'new';\n";
    $files = new class extends Filesystem
    {
        public bool $replaced = false;

        public function replace($path, $content, $mode = null)
        {
            $this->replaced = true;

            parent::replace($path, $content, $mode);
        }
    };
    $file = new SchemaFile($files, config(), app());

    expect($file->write($php))->toBeTrue()
        ->and($files->replaced)->toBeTrue()
        ->and(file_get_contents($path))->toBe($php);
});

test('write keeps the existing file mode', function () {
    $path = SchemaFileTestFiles::path();
    $file = app(SchemaFile::class);
    $file->write("<?php return 'old';\n");
    chmod($path, 0640);

    $file->write("<?php return 'new';\n");

    clearstatcache(true, $path);
    expect(fileperms($path) & 0777)->toBe(0640)
        ->and(file_get_contents($path))->toBe("<?php return 'new';\n");
});

test('write leaves an unchanged file untouched', function () {
    $path = SchemaFileTestFiles::path();
    $file = app(SchemaFile::class);
    $php = "<?php return 'same';\n";
    $file->write($php);
    $inode = fileinode($path);
    $modified = filemtime($path);

    expect($file->write($php))->toBeFalse();

    clearstatcache(true, $path);
    expect(fileinode($path))->toBe($inode)
        ->and(filemtime($path))->toBe($modified);
});

test('a parse failure leaves the old file untouched', function () {
    $path = SchemaFileTestFiles::path();
    $file = app(SchemaFile::class);
    $old = "<?php return 'old';\n";
    $file->write($old);

    expect(fn () => $file->write('<?php return new class {;'))
        ->toThrow(RuntimeException::class, 'the existing file was not changed')
        ->and(file_get_contents($path))->toBe($old);
});

test('load returns the schema from an absolute file path', function () {
    $path = SchemaFileTestFiles::path();
    config()->set('phema.schema_file', $path);
    $file = app(SchemaFile::class);
    $file->write(<<<'PHP'
<?php

use Phema\PhemaSchema;

return new class extends PhemaSchema
{
    public function definition(): void {}

    public function migrations(): array
    {
        return ['2024_01_01_000000_create_posts_table'];
    }
};
PHP);

    $schema = $file->load();

    expect($schema)->toBeInstanceOf(PhemaSchema::class)
        ->and($schema->migrations())->toBe(['2024_01_01_000000_create_posts_table']);
});

test('load explains when the file is missing', function () {
    $path = SchemaFileTestFiles::path();

    expect(fn () => app(SchemaFile::class)->load())
        ->toThrow(RuntimeException::class, "Phema schema file [{$path}] is missing or is not a file.");
});

test('load rejects a file that returns something else', function () {
    $path = SchemaFileTestFiles::path();
    $file = app(SchemaFile::class);
    $file->write("<?php return ['not a schema'];\n");

    expect(fn () => $file->load())
        ->toThrow(UnexpectedValueException::class, 'must return an instance of ['.PhemaSchema::class.']');
});
