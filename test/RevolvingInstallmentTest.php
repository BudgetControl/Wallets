<?php declare(strict_types=1);

namespace Budgetcontrol\Test;

use Budgetcontrol\Wallet\Http\Controller\WalletController;
use Budgetcontrol\Wallet\Exceptions\NotValidWalletException;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use ReflectionProperty;
use Phinx\Db\Adapter\SQLiteAdapter;
use Symfony\Component\Console\Output\NullOutput;

$loader = require (getenv('WALLETS_TEST_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php');
$loader->addPsr4('Budgetcontrol\\Wallet\\', __DIR__ . '/../src/');
require_once (getenv('BUDGETCONTROL_BALANCE_MIGRATION') ?: __DIR__ . '/../vendor/budgetcontrol/schema-registry-service/resources/migrations/20261221000000_calculate_manual_wallet_balances.php');

final class RevolvingInstallmentTest extends TestCase
{
    private DB $db;
    private ReflectionProperty $capsuleInstance;
    private ?DB $previousCapsule;
    private ?ConnectionResolverInterface $previousResolver;
    private mixed $previousDispatcher;
    private ?string $previousAppKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->capsuleInstance = new ReflectionProperty(DB::class, 'instance');
        $this->previousCapsule = $this->capsuleInstance->getValue();
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousDispatcher = Model::getEventDispatcher();
        $this->previousAppKey = $_ENV['APP_KEY'] ?? null;
        $_ENV['APP_KEY'] = 'base64:' . base64_encode(str_repeat('k', 32));
        $this->db = new DB();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        Model::unsetEventDispatcher();
        $this->db->bootEloquent();
        $this->db->schema()->create('wallets', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('uuid');
            $table->string('name');
            $table->string('color');
            $table->string('type');
            $table->integer('currency');
            $table->integer('workspace_id');
            $table->decimal('balance', 10, 2);
            $table->boolean('exclude_from_stats')->default(false);
            $table->boolean('installement')->default(false);
            $table->decimal('installement_value', 10, 2)->nullable();
            $table->string('installement_type')->default('fixed');
            $table->integer('payment_account')->nullable();
            $table->date('closing_date')->nullable();
            $table->date('invoice_date')->nullable();
            $table->integer('sorting')->default(0);
            $table->decimal('credit_limit', 10, 2)->nullable();
            $table->decimal('voucher_value', 10, 2)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $this->db->getConnection()->statement('CREATE TABLE sync_account_settings (account_id INTEGER, workspace_id INTEGER)');
        $this->db->getConnection()->statement('CREATE TABLE entries (id INTEGER PRIMARY KEY, account_id INTEGER, workspace_id INTEGER, amount DECIMAL(20,2), type TEXT, confirmed BOOLEAN DEFAULT true, planned BOOLEAN DEFAULT false, deleted_at TEXT)');
        $this->db->getConnection()->statement('CREATE VIEW aggregated_balances AS SELECT * FROM wallets');
        $migration = new \CalculateManualWalletBalances('test', 20261221000000, null, new NullOutput());
        $migration->setAdapter(new SQLiteAdapter(['adapter' => 'sqlite', 'connection' => $this->db->getConnection()->getPdo(), 'name' => ':memory:'], null, new NullOutput()));
        $migration->up();
    }

    protected function tearDown(): void
    {
        try {
            $this->db->getConnection()->disconnect();
        } finally {
            $this->capsuleInstance->setValue(null, $this->previousCapsule);
            if ($this->previousResolver === null) {
                Model::unsetConnectionResolver();
            } else {
                Model::setConnectionResolver($this->previousResolver);
            }
            if ($this->previousDispatcher === null) {
                Model::unsetEventDispatcher();
            } else {
                Model::setEventDispatcher($this->previousDispatcher);
            }
            if ($this->previousAppKey === null) {
                unset($_ENV['APP_KEY']);
            } else {
                $_ENV['APP_KEY'] = $this->previousAppKey;
            }
            parent::tearDown();
        }
    }

    public function testCreatesAndReturnsThePercentageConfiguration(): void
    {
        $created = $this->call('store', $this->payload());
        self::assertSame('percentage', $created['installement_type']);
        self::assertSame(10.0, (float) $created['installement_value']);
        self::assertTrue((bool) $created['installement']);

        $shown = $this->call('show', [], $created['uuid']);
        self::assertSame('percentage', $shown['installement_type']);
        self::assertSame(10.0, (float) $shown['installement_value']);
    }

    public function testUpdatesTheModeEvenThoughTheSharedModelDoesNotMassAssignIt(): void
    {
        $created = $this->call('store', $this->payload());
        $updated = $this->call('update', $this->payload(['installement_type' => 'fixed', 'installement_value' => 150]), $created['uuid']);

        self::assertSame('fixed', $updated['installement_type']);
        self::assertSame(150.0, (float) $updated['installement_value']);
    }

    public function testExistingClientsDefaultToFixedInstallments(): void
    {
        $payload = $this->payload(['installement_value' => 100]);
        unset($payload['installement_type']);
        self::assertSame('fixed', $this->call('store', $payload)['installement_type']);
    }

    public function testAnUpdateWithoutTheModePreservesTheExistingConfiguration(): void
    {
        $created = $this->call('store', $this->payload());
        $payload = $this->payload(['name' => 'Renamed card']);
        unset($payload['installement_type']);
        $updated = $this->call('update', $payload, $created['uuid']);

        self::assertSame('percentage', $updated['installement_type']);
        self::assertSame('Renamed card', $updated['name']);
    }

    public function testManualBalanceIncludesOpeningMovementsAndDeletion(): void
    {
        $wallet = $this->call('store', $this->payload(['balance' => 500]));
        $id = $this->db->table('wallets')->where('uuid', $wallet['uuid'])->value('id');
        $this->db->table('entries')->insert(['account_id' => $id, 'workspace_id' => 1, 'type' => 'expenses', 'amount' => -100]);
        self::assertEquals(400, $this->call('show', [], $wallet['uuid'])['balance']);
        $this->db->table('entries')->update(['amount' => -150]);
        self::assertEquals(350, $this->call('show', [], $wallet['uuid'])['balance']);
        $this->db->table('entries')->update(['deleted_at' => '2026-12-01']);
        self::assertEquals(500, $this->call('show', [], $wallet['uuid'])['balance']);
        self::assertArrayNotHasKey('opening_balance', $this->call('show', [], $wallet['uuid']));
    }

    public function testSettingAManualBalanceIsIdempotentAndFutureMovementsStillApply(): void
    {
        $wallet = $this->call('store', $this->payload(['balance' => 500]));
        $id = $this->db->table('wallets')->where('uuid', $wallet['uuid'])->value('id');
        $this->db->table('entries')->insert(['account_id' => $id, 'workspace_id' => 1, 'type' => 'expenses', 'amount' => -100]);
        self::assertEquals(700, $this->call('balance', ['amount' => 700], $wallet['uuid'])['balance']);
        self::assertEquals(700, $this->call('balance', ['amount' => 700], $wallet['uuid'])['balance']);
        $this->db->table('entries')->update(['amount' => -110]);
        self::assertEquals(690, $this->call('show', [], $wallet['uuid'])['balance']);
    }

    public function testWalletEditSetsTheRequestedCurrentBalance(): void
    {
        $wallet = $this->call('store', $this->payload(['balance' => 500]));
        $id = $this->db->table('wallets')->where('uuid', $wallet['uuid'])->value('id');
        $this->db->table('entries')->insert(['account_id' => $id, 'workspace_id' => 1, 'type' => 'expenses', 'amount' => -100]);
        self::assertEquals(800, $this->call('update', $this->payload(['balance' => 800]), $wallet['uuid'])['balance']);
        self::assertEquals(800, $this->call('show', [], $wallet['uuid'])['balance']);
    }

    public function testBankWalletKeepsItsSnapshotDuringEntryChangesAndWalletEdits(): void
    {
        $wallet = $this->call('store', $this->payload(['balance' => 1500]));
        $id = $this->db->table('wallets')->where('uuid', $wallet['uuid'])->value('id');
        $this->db->table('sync_account_settings')->insert(['account_id' => $id, 'workspace_id' => 1]);
        $this->db->table('entries')->insert(['account_id' => $id, 'workspace_id' => 1, 'type' => 'expenses', 'amount' => -100]);
        self::assertEquals(1500, $this->call('show', [], $wallet['uuid'])['balance']);
        self::assertEquals(1500, $this->call('update', $this->payload(['balance' => -999]), $wallet['uuid'])['balance']);
        $request = (new ServerRequestFactory())->createServerRequest('PATCH', '/')->withParsedBody(['amount' => 25]);
        $response = (new WalletController())->balance($request, new Response(), ['wsid' => 1, 'uuid' => $wallet['uuid']]);
        self::assertSame(409, $response->getStatusCode());
        $this->db->table('entries')->delete();
        $this->db->table('wallets')->where('id', $id)->update(['balance' => 1600]);
        self::assertEquals(1600, $this->call('show', [], $wallet['uuid'])['balance']);
    }

    public function testBalanceEndpointCannotModifyAnotherWorkspace(): void
    {
        $wallet = $this->call('store', $this->payload());
        $request = (new ServerRequestFactory())->createServerRequest('PATCH', '/')->withParsedBody(['amount' => 25]);
        $response = (new WalletController())->balance($request, new Response(), ['wsid' => 2, 'uuid' => $wallet['uuid']]);
        self::assertSame(404, $response->getStatusCode());
        self::assertEquals(-1000, $this->call('show', [], $wallet['uuid'])['balance']);
    }

    public function testListReturnsTheSameCalculatedBalancesAsShow(): void
    {
        $wallet = $this->call('store', $this->payload(['balance' => 500]));
        $id = $this->db->table('wallets')->where('uuid', $wallet['uuid'])->value('id');
        $this->db->table('entries')->insert(['account_id' => $id, 'workspace_id' => 1, 'type' => 'expenses', 'amount' => -20]);
        $list = $this->call('index', []);
        self::assertCount(1, $list);
        self::assertEquals(480, $list[0]['balance']);
        self::assertArrayNotHasKey('opening_balance', $list[0]);
    }

    public function testVoucherOpeningAndCorrectionsAreConvertedExactlyOnce(): void
    {
        $wallet = $this->call('store', $this->payload(['type' => 'voucher', 'balance' => 20, 'voucher_value' => 5]));
        self::assertEquals(100, $wallet['balance']['value_in_valut']);
        $id = $this->db->table('wallets')->where('uuid', $wallet['uuid'])->value('id');
        $this->db->table('entries')->insert(['account_id' => $id, 'workspace_id' => 1, 'type' => 'expenses', 'amount' => -10]);
        self::assertEquals(18, $this->call('show', [], $wallet['uuid'])['balance']['value_in_voucher']);
        $corrected = $this->call('balance', ['amount' => 30], $wallet['uuid']);
        self::assertEquals(150, $corrected['balance']['value_in_valut']);
        self::assertEquals(30, $corrected['balance']['value_in_voucher']);
    }

    #[DataProvider('invalidConfigurations')]
    public function testRejectsInvalidConfigurations(string $mode, mixed $value): void
    {
        $this->expectException(NotValidWalletException::class);
        $this->call('store', $this->payload(['installement_type' => $mode, 'installement_value' => $value]));
    }

    public static function invalidConfigurations(): array
    {
        return [
            ['percentage', 0], ['percentage', -1], ['percentage', 100.01],
            ['percentage', 'invalid'], ['percentage', null], ['percentage', '1e9999'],
            ['fixed', 0], ['fixed', -1], ['unsupported', 10],
        ];
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Revolving', 'type' => 'credit-card-revolving', 'color' => '#ffffff',
            'currency' => 1, 'balance' => -1000, 'exclude_from_stats' => false,
            'invoice_date' => '2026-12-15', 'closing_date' => '2026-12-01', 'payment_account' => 1,
            'installement_type' => 'percentage', 'installement_value' => 10,
        ];
    }

    private function call(string $method, array $body, ?string $uuid = null): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/wallet')->withParsedBody($body);
        $response = (new WalletController())->$method($request, new Response(), ['wsid' => 1, 'uuid' => $uuid]);
        self::assertSame($method === 'store' ? 201 : 200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
