<?php

declare(strict_types=1);

namespace Tests\Atom\AllowedValue;

use App\Models\User;
use Atom\AllowedValue\AllowedList;
use Atom\AllowedValue\AllowedValue;
use Atom\AllowedValue\AllowedValueException;
use Atom\Atom;
use Atom\DataBase\Database;
use Atom\DataBase\DbModel;
use Atom\Form\Form;
use Atom\Model;
use Atom\Modules\AccessGuard\BannedEntity;
use Atom\Modules\Translation\TranslationCatalog;
use Atom\Modules\Translation\TranslationSettings;
use Atom\Modules\Translation\Translator;
use Atom\Modules\VisitorStats\LogEvent;
use Atom\Security\SafetyDataStructureVariable;
use Closure;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Database\TestDatabases;
use Tests\Atom\Kernel\TestApplication;

/**
 * Lists of values from the table `allowed_values`: names in code, checks of models, labels and select fields.
 */
final class AllowedValuesTest extends TestCase
{
    use TestApplication;
    use TestDatabases;

    private Database $database;
    private Atom $app;

    #[DataProvider('databases')]
    public function testNamesReplaceNumbers(string $driver): void
    {
        $this->open($driver);
        $statuses = allowed('users.status_id');

        self::assertSame(70, $statuses->id('active'));
        self::assertSame([72, 74], $statuses->ids('suspended', 'permanent_banned'));
        self::assertSame('suspended', $statuses->key(72));
        self::assertTrue($statuses->is(72, 'active', 'suspended'));
        self::assertTrue($statuses->is('72', 'suspended'), 'A database may give a number as text.');
        self::assertFalse($statuses->is(null, 'active'));
        self::assertFalse($statuses->is(999, 'active'));
        self::assertFalse($statuses->is(48, 'active'), 'It is a role, not a status.');
        self::assertContains('users.role_id', $this->app->allowedValues->names());
    }

    /**
     * @return iterable<string, array{Closure(): mixed, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'name' => [static fn() => allowed('users.status_id')->id('actve'), '/"actve" is not allowed in users\.status_id\. Allowed values: pending_verification, active, /'];
        yield 'name in a comparison' => [static fn() => allowed('users.status_id')->is(70, 'actve'), '/actve/'];
        yield 'number instead of a name' => [static fn() => allowed('users.status_id')->id('70'), '/"70" is not allowed/'];
        yield 'number of another list' => [static fn() => allowed('users.status_id')->key(48), '/"48" is not allowed/'];
        yield 'list' => [static fn() => allowed('users.statuss_id'), '/no list "users\.statuss_id"\. Lists: .*users\.status_id/'];
        yield 'list without a column' => [static fn() => allowed('users'), '/no list "users"/'];
    }

    /**
     * @param Closure(): mixed $ask
     */
    #[DataProvider('mistakes')]
    public function testMistakeSaysWhatIsCorrect(Closure $ask, string $message): void
    {
        $this->open();
        $this->expectException(AllowedValueException::class);
        $this->expectExceptionMessageMatches($message);
        $ask();
    }

    public function testNothingWorksWithoutADatabase(): void
    {
        $this->startApplication(null);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('needs a database');
        allowed('users.status_id');
    }

    public function testSwitchedOffValueIsKnownButNotOffered(): void
    {
        $list = new AllowedList('orders.status_id', [
            new AllowedValue(3, 'orders.status_id', 'sent', 'Sent', sortOrder: 2),
            new AllowedValue(1, 'orders.status_id', 'new', 'New', sortOrder: 1),
            new AllowedValue(2, 'orders.status_id', 'old', 'Old', sortOrder: 0, isActive: false),
        ]);

        self::assertSame('old', $list->key(2));
        self::assertTrue($list->is(2, 'old'));
        self::assertFalse($list->accepts(2));
        self::assertTrue($list->accepts('new'));
        self::assertSame([1 => 'New', 3 => 'Sent'], $list->options());
        self::assertSame([2 => 'Old', 1 => 'New', 3 => 'Sent'], $list->options(2), 'An edited row does not lose its value.');
        self::assertSame([['id' => 1, 'key' => 'new', 'label' => 'New'], ['id' => 3, 'key' => 'sent', 'label' => 'Sent']], $list->forScript());
        self::assertCount(3, $list->all());
    }

    public function testCacheIsSharedAndForgotten(): void
    {
        $this->open();
        $other = new SafetyDataStructureVariable($this->database, cacheTtl: 60);
        self::assertSame('Private', $this->labelInDatabase());
        $revision = $other->revision();
        $this->database->updateRows('allowed_values', ['value_label' => 'Changed'], ['id' => 45]);
        self::assertSame($revision, $other->revision());
        $this->app->allowedValues->forget();
        self::assertNotSame($revision, $other->revision());
        self::assertSame('Changed', allowed('users.account_type_id')->label(45));
        $this->database->updateRows('allowed_values', ['value_label' => 'Private'], ['id' => 45]);
        $this->app->allowedValues->forget();
    }

    #[DataProvider('databases')]
    public function testModelRefusesValueFromAnotherList(string $driver): void
    {
        $this->open($driver);
        $person = $this->newPerson();
        $person->roleId = 46;
        try {
            $person->save();
            self::fail('An account type was stored as a role.');
        } catch (AllowedValueException $e) {
            self::assertStringContainsString('"46" is not allowed in users.role_id', $e->getMessage());
        }
        self::assertFalse(User::exists(['username' => $person->username]));

        $person->roleId = null;
        $person->save();
        self::assertSame([45, 111, 70], [$person->accountTypeId, $person->roleId, $person->statusId], 'Defaults are given by name.');

        $found = User::findOne(['id' => $person->id]);
        self::assertInstanceOf(User::class, $found);
        $found->statusId = 0;
        self::assertRefused(static fn() => $found->saveChanges('statusId'));
        self::assertRefused(static fn() => User::updateWhere(['statusId' => 48], ['id' => $found->id]));
        self::assertRefused(static fn() => User::insertBatch([['username' => 'x', 'status_id' => 48]]));
        self::assertSame(1, User::updateWhere(['statusId' => 72], ['id' => $found->id]));
        $found = User::findOne(['id' => $person->id]);
        self::assertInstanceOf(User::class, $found);
        self::assertFalse($found->isAllowedToSignIn());
        User::deleteWhere(['id' => $person->id]);
    }

    public function testOldRowKeepsSwitchedOffValueButNewOneCannotHaveIt(): void
    {
        $this->open();
        $person = $this->newPerson();
        $person->accountTypeId = allowed('users.account_type_id')->id('education');
        $person->save();
        $this->database->updateRows('allowed_values', ['is_active' => 0], ['id' => 66]);
        $this->app->allowedValues->forget();
        try {
            $person->firstName = 'Ola';
            self::assertSame(1, $person->saveChanges('firstName', 'accountTypeId'));
            $another = $this->newPerson();
            $another->accountTypeId = 66;
            self::assertRefused(static fn() => $another->save());
            $person->accountTypeId = 45;
            $person->saveChanges('accountTypeId');
            $person->accountTypeId = 66;
            self::assertRefused(static fn() => $person->saveChanges('accountTypeId'));
        } finally {
            $this->database->updateRows('allowed_values', ['is_active' => 1], ['id' => 66]);
            User::deleteWhere(['id' => $person->id]);
            $this->app->allowedValues->forget();
        }
    }

    public function testChecksOfModelsCanBeSwitchedOff(): void
    {
        $this->open(config: ['database' => ['allowedValues' => ['checkModels' => false]]]);
        $person = $this->newPerson();
        $person->roleId = 46;
        self::assertTrue($person->save());
        User::deleteWhere(['id' => $person->id]);
    }

    public function testRuleAndSelectFieldOfAModel(): void
    {
        $this->open();
        $form = new AllowedValueTestForm();
        $form->status = 46;
        self::assertFalse($form->validate());
        self::assertSame(['status' => ['Selected value is not allowed']], $form->errors);
        $form->status = 72;
        self::assertTrue($form->validate());

        $html = new Form()->selectField($form, 'status')->renderInput();
        self::assertStringContainsString('<option value="72" selected>suspended</option>', $html);
        self::assertStringContainsString('<option value="70" >active</option>', $html);

        $person = new User();
        $person->statusId = 70;
        self::assertStringContainsString('<option value="70" selected>active</option>', new Form()->autoField($person, 'statusId')->renderInput());
        self::assertStringNotContainsString('<select', new Form()->autoField($person, 'username')->renderInput());
        self::assertNull($person->allowedList('username'));
    }

    public function testRuleWithoutAListIsAMistake(): void
    {
        $this->open();
        $form = new class extends Model {
            public int $kind = 1;

            #[Override]
            public function rules(): array
            {
                return ['kind' => [self::RULE_ALLOWED]];
            }
        };
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not know the list');
        $form->validate();
    }

    public function testModelNamesListsOfOtherColumns(): void
    {
        $this->open();
        $this->database->rawExecute("CREATE TABLE {$this->database->quotedTable('allowed_test_notes')} (id INTEGER PRIMARY KEY, author_status_id INT, kind TEXT)");
        try {
            $note = new AllowedValueTestNote();
            $note->id = 1;
            $note->authorStatusId = 45;
            self::assertRefused(static fn() => $note->save());
            $note->authorStatusId = 70;
            self::assertTrue($note->save());
            self::assertRefused(static fn() => AllowedValueTestNote::updateWhere(['authorStatusId' => 45], ['id' => 1]));
        } finally {
            $this->database->rawExecute("DROP TABLE {$this->database->quotedTable('allowed_test_notes')}");
        }
    }

    public function testLabelsAreInTheLanguageOfTheVisitor(): void
    {
        $this->open();
        $this->translate();
        $statuses = allowed('users.status_id');

        self::assertSame('Zawieszone', $statuses->label('suspended'));
        self::assertSame('Suspended', $statuses->label(72, 'en'));
        $this->app->translator?->setLocale('en');
        self::assertSame('Waiting for confirmation', $statuses->options()[69]);
        self::assertSame(['id' => 70, 'key' => 'active', 'label' => 'Active'], $statuses->forScript()[1]);

        $own = new AllowedList('users.status_id', [new AllowedValue(1, 'users.status_id', 'own', 'Własny')], static fn(): ?string => null);
        self::assertSame('Własny', $own->label('own'), 'Without a translation the label from the table stays.');
    }

    /**
     * Every value of the framework has a name in both languages.
     */
    public function testValuesOfTheFrameworkAreTranslated(): void
    {
        $this->open();
        $this->translate();
        foreach ($this->app->allowedValues->names() as $name) {
            foreach (allowed($name)->all() as $value) {
                foreach (['pl', 'en'] as $locale) {
                    self::assertTrue($this->app->translator?->has("allowed.{$name}.{$value->key}", $locale), "{$locale}: {$name}.{$value->key}");
                }
            }
        }
    }

    #[DataProvider('databases')]
    public function testEventIsLoggedByNames(string $driver): void
    {
        $this->open($driver);
        $log = new LogEvent($this->database, $this->app->log, $this->app->datetime, $this->app->safetyDataStructureVariable, connectionIpId: 1);
        $id = $log->add('server', 'server_reload', 'warning', 'admin', 'Reloaded');
        $row = $this->database->fetchRow('system_events', ['id' => $id]);
        self::assertSame([77, 35, 43], [(int) $row['event_type_id'], (int) $row['severity_id'], (int) $row['actor_type_id']]);

        $this->expectException(AllowedValueException::class);
        $log->add('server', 'server_reload', 'warnin', 'admin', 'Reloaded');
    }

    public function testNumbersOfBansAreTheOnesFromTheTable(): void
    {
        $this->open();
        $list = allowed('connections_banned.entity_type_id');
        self::assertSame(
            ['ip', 'fingerprint', 'ip_range', 'user_agent_hash'],
            \array_map(static fn(BannedEntity $entity): string => $list->key($entity->value), BannedEntity::cases()),
        );
    }

    public function testDatabaseWithoutTheTableHasNoLists(): void
    {
        $app = $this->startApplication(self::connect('sqlite', 'none_'));
        self::assertSame([], $app->allowedValues->names());
        self::assertSame([], $app->allowedValues->ofTable('users'));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function open(string $driver = 'sqlite', array $config = []): void
    {
        $this->database = self::migratedDatabase($driver);
        $this->app = $this->startApplication($this->database, $config);
    }

    private function translate(): void
    {
        $root = \dirname(__DIR__, 3);
        $this->app->translator = new Translator(
            new TranslationSettings('pl', 'en', ['pl', 'en'], directory: "{$root}/resources/lang"),
            new TranslationCatalog(["{$root}/resources/lang"]),
            app: $this->app,
        );
    }

    private function labelInDatabase(): string
    {
        $this->database->updateRows('allowed_values', ['value_label' => 'Private'], ['id' => 45]);
        $this->app->allowedValues->forget();

        return allowed('users.account_type_id')->label('private');
    }

    private function newPerson(): User
    {
        $person = new User();
        $person->username = 'p' . \bin2hex(\random_bytes(6));
        $person->email = "{$person->username}@example.test";
        $person->password = 'x';

        return $person;
    }

    private static function assertRefused(Closure $change): void
    {
        try {
            $change();
        } catch (AllowedValueException $e) {
            self::assertStringContainsString('is not allowed in', $e->getMessage());

            return;
        }
        self::fail('The value should be refused.');
    }
}

final class AllowedValueTestForm extends Model
{
    public ?int $status = null;

    #[Override]
    public function rules(): array
    {
        return ['status' => [[self::RULE_ALLOWED, 'list' => 'users.status_id']]];
    }

    #[Override]
    public function form(): array
    {
        return ['status' => ['options' => 'users.status_id']];
    }
}

final class AllowedValueTestNote extends DbModel
{
    public ?int $id = null;
    public ?int $authorStatusId = null;

    #[Override]
    public static function tableName(): string
    {
        return 'allowed_test_notes';
    }

    /**
     * @return array<int|string, string>
     */
    #[Override]
    public static function attributes(): array
    {
        return ['id', 'authorStatusId'];
    }

    #[Override]
    public static function allowedLists(): array
    {
        return ['authorStatusId' => 'users.status_id'];
    }
}
