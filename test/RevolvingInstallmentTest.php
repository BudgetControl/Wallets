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

$loader = require (getenv('WALLETS_TEST_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php');
$loader->addPsr4('Budgetcontrol\\Wallet\\', __DIR__ . '/../src/');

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
