<?php

declare(strict_types=1);

namespace Nex\Tests\Database;

use Exception;
use Nex\Container\Container;
use Nex\Database\Connection;
use Nex\Database\Contracts\DatabaseManagerInterface;
use Nex\Database\DatabaseManager;
use Nex\Database\Migrations\Migration;
use Nex\Database\Migrations\Migrator;
use Nex\Database\Migrations\Schema\Blueprint;
use Nex\Database\Migrations\Schema\Schema;
use Nex\Database\Model;
use PDO;
use PHPUnit\Framework\TestCase;

class DatabaseTest extends TestCase
{
    private Connection $connection;
    private DatabaseManager $manager;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $this->connection = new Connection($pdo, 'sqlite');

        // Setup test schema
        $schema = new Schema($this->connection);
        $schema->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        $container = Container::getInstance();
        $this->manager = new class($this->connection) extends DatabaseManager {
            public function __construct(private Connection $conn)
            {
                parent::__construct();
            }
            public function connection(?string $name = null): Connection
            {
                return $this->conn;
            }
        };
        $container->instance(DatabaseManagerInterface::class, $this->manager);
    }

    public function testInsertAndSelect(): void
    {
        $id = $this->connection->table('users')->insertGetId([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'status' => 'active',
        ]);

        $this->assertSame(1, $id);

        $user = $this->connection->table('users')->where('id', 1)->first();
        $this->assertNotNull($user);
        $this->assertSame('Alice', $user['name']);
        $this->assertSame('alice@example.com', $user['email']);
    }

    public function testWhereInAndCount(): void
    {
        $this->connection->table('users')->insert(['name' => 'Bob', 'email' => 'bob@example.com']);
        $this->connection->table('users')->insert(['name' => 'Charlie', 'email' => 'charlie@example.com']);

        $count = $this->connection->table('users')->whereIn('name', ['Bob', 'Charlie'])->count();
        $this->assertSame(2, $count);
    }

    public function testTransactionsRollback(): void
    {
        try {
            $this->manager->transaction(function (Connection $conn) {
                $conn->table('users')->insert(['name' => 'Ghost', 'email' => 'ghost@example.com']);
                throw new Exception('Simulated failure');
            });
        } catch (Exception) {
            // expected
        }

        $count = $this->connection->table('users')->where('name', 'Ghost')->count();
        $this->assertSame(0, $count);
    }

    public function testSqlOperatorInjectionIsPrevented(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Illegal SQL operator');

        $this->connection->table('users')->where('name', 'OR 1=1 --', 'value')->get();
    }

    public function testActiveRecordModel(): void
    {
        $user = UserModel::create([
            'name' => 'Diana',
            'email' => 'diana@example.com',
        ]);

        $this->assertSame(1, $user->id);

        // Update
        $user->name = 'Diana Prince';
        $user->save();

        $found = UserModel::find(1);
        $this->assertNotNull($found);
        $this->assertSame('Diana Prince', $found->name);

        // Delete
        $found->delete();
        $this->assertNull(UserModel::find(1));
    }

    public function testMigratorRunAndRollback(): void
    {
        $migrator = new Migrator($this->connection, 'test_migrations');
        $migrator->ensureMigrationTable();

        $this->assertSame(0, $migrator->getLastBatchNumber());

        $tempDir = sys_get_temp_dir() . '/nex_migrations_' . bin2hex(random_bytes(4));
        mkdir($tempDir);

        $migrationFile = $tempDir . '/2026_01_01_000000_create_posts_table.php';
        file_put_contents($migrationFile, <<<'PHP'
<?php
use Nex\Database\Migrations\Migration;
use Nex\Database\Migrations\Schema\Blueprint;
use Nex\Database\Migrations\Schema\Schema;

return new class extends Migration {
    public function up(Schema $schema): void {
        $schema->create('posts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
        });
    }
    public function down(Schema $schema): void {
        $schema->dropIfExists('posts');
    }
};
PHP
        );

        $migrated = $migrator->run($tempDir);
        $this->assertSame(['2026_01_01_000000_create_posts_table'], $migrated);
        $this->assertSame(1, $migrator->getLastBatchNumber());

        // Verify table exists by inserting
        $this->connection->table('posts')->insert(['title' => 'First Post']);
        $this->assertSame(1, $this->connection->table('posts')->count());

        // Rollback
        $rolledBack = $migrator->rollback($tempDir);
        $this->assertSame(['2026_01_01_000000_create_posts_table'], $rolledBack);

        // Cleanup
        unlink($migrationFile);
        rmdir($tempDir);
    }

    public function testModelFillFailsClosedWhenFillableEmptyAndHiddenStripsFields(): void
    {
        $model = new UnguardedDefaultModel(['name' => 'Mallory', 'is_admin' => true]);
        $this->assertNull($model->name);
        $this->assertNull($model->is_admin);

        $user = new UserModel(['name' => 'Alice', 'secret' => 'top-secret'], exists: true);
        $arr = $user->toArray();
        $this->assertSame('Alice', $arr['name']);
        $this->assertArrayNotHasKey('secret', $arr);
    }

    public function testBlueprintRejectsSqlInjectionIdentifiersAndEscapesDefaults(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $conn = new Connection($pdo, 'sqlite');
        $schema = new Schema($conn);

        $bp = new Blueprint('users');
        $bp->string('uuid')->primary();
        $bp->boolean('active')->default(false);
        $bp->string('note')->default("O'Brien");
        $sql = $bp->toSql($conn);

        $this->assertStringContainsString('"uuid" TEXT PRIMARY KEY NOT NULL', $sql);
        $this->assertStringContainsString('"active" INTEGER NOT NULL DEFAULT 0', $sql);
        $this->assertStringContainsString("DEFAULT 'O''Brien'", $sql);

        $this->expectException(\InvalidArgumentException::class);
        $schema->dropIfExists('users"; DROP TABLE users; --');
    }

    public function testQueryBuilderWhereInEmptyCountOffsetLimitAndCompilerAllowlist(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $conn = new Connection($pdo, 'sqlite');
        $qb = (new \Nex\Database\QueryBuilder($conn))->from('items');

        $qb->insert(['name' => 'Alpha']);
        $id = $qb->insertGetId(['name' => 'Beta']);
        $this->assertNotEmpty($id);

        // Empty whereIn compiles to 1 = 0
        $emptySql = (new \Nex\Database\QueryBuilder($conn))->from('items')->whereIn('id', [])->toSql();
        $this->assertStringContainsString('1 = 0', $emptySql);
        $this->assertSame([], (new \Nex\Database\QueryBuilder($conn))->from('items')->whereIn('id', [])->get());

        // count() resets orders, limit, offset
        $total = (new \Nex\Database\QueryBuilder($conn))
            ->from('items')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->offset(1)
            ->count();
        $this->assertSame(2, $total);

        // OFFSET without LIMIT emits LIMIT -1 on sqlite
        $offsetSql = (new \Nex\Database\QueryBuilder($conn))->from('items')->offset(5)->toSql();
        $this->assertStringContainsString('LIMIT -1 OFFSET 5', $offsetSql);

        // Case-insensitive AS and allowed aggregate function
        $compiler = new \Nex\Database\Compilers\SqlCompiler('sqlite');
        $this->assertSame('COUNT(*) AS "total"', $compiler->wrap('COUNT(*) as total'));

        // Empty insert throws InvalidArgumentException
        try {
            $compiler->compileInsert('items', []);
            $this->fail('Expected InvalidArgumentException for empty insert.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Disallowed SQL function throws InvalidArgumentException
        $this->expectException(\InvalidArgumentException::class);
        $compiler->wrap('SLEEP(1)');
    }
}

class UserModel extends Model
{
    protected static string $table = 'users';
    protected array $fillable = ['name', 'email', 'status'];
    protected array $hidden = ['secret'];
}

class UnguardedDefaultModel extends Model
{
    protected static string $table = 'users';
}
