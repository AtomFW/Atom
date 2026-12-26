<?php

declare(strict_types=1);

namespace Tests\Atom\Modules;

use Atom\AllowedValue\AllowedValueException;
use Atom\Atom;
use Atom\Modules\AllowedValueScript\AllowedValueScript;
use LogicException;
use PHPUnit\Framework\TestCase;
use Tests\Atom\Database\TestDatabases;
use Tests\Atom\Kernel\TestApplication;

/**
 * Lists from `allowed_values` for JavaScript, also under Runner directives.
 */
final class AllowedValueScriptTest extends TestCase
{
    use TestApplication;
    use TestDatabases;

    private function open(string $lists): Atom
    {
        $app = $this->startApplication(self::migratedDatabase('sqlite'), ['database' => ['allowedValues' => ['scriptLists' => $lists]]]);
        new AllowedValueScript()->boot($app);

        return $app;
    }

    public function testGivesOnlyNamedLists(): void
    {
        $app = $this->open('users.account_type_id, users.status_id');
        $types = $app->allowedValues->list('users.account_type_id')->forScript();

        [$status, $one, $response] = $this->send('GET', '/_atom/allowed/users.account_type_id');
        self::assertSame([200, $types], [$status, $one]);
        self::assertStringContainsString('private', (string) $response->getHeader('Cache-Control'));

        self::assertSame(['users.account_type_id', 'users.status_id'], \array_keys($this->send('GET', '/_atom/allowed')[1]));
        self::assertSame(['users.account_type_id' => $types], $this->send('GET', '/_atom/allowed?lists=users.account_type_id')[1]);

        foreach (['/users.role_id', '?lists=users.role_id', '?lists=users.status_id,users.role_id', '?lists=missing.list'] as $closed) {
            self::assertSame(404, $this->send('GET', '/_atom/allowed' . $closed)[0], $closed);
        }
    }

    public function testUnchangedListsAreNotSentAgain(): void
    {
        $this->open('users.status_id');
        $etag = (string) $this->send('GET', '/_atom/allowed')[2]->getHeader('ETag');

        self::assertSame(304, $this->send('GET', '/_atom/allowed', headers: ['If-None-Match' => $etag])[0]);
    }

    public function testWithoutListsThereIsNoAddress(): void
    {
        $this->open('');

        self::assertSame(404, $this->send('GET', '/_atom/allowed')[0]);
        self::assertSame(404, $this->send('GET', '/_atom/allowed/users.status_id')[0]);
    }

    public function testNeedsADatabaseOnlyWhenListsAreNamed(): void
    {
        $app = $this->startApplication(null, ['database' => []]);
        new AllowedValueScript()->boot($app);

        $app = $this->startApplication(null, ['database' => ['allowedValues' => ['scriptLists' => 'users.status_id']]]);
        $this->expectException(LogicException::class);
        new AllowedValueScript()->boot($app);
    }

    public function testManyListsAtOnce(): void
    {
        $values = $this->open('')->allowedValues;

        self::assertSame(['users.status_id' => $values->list('users.status_id')->forScript()], $values->forScript(['users.status_id']));
        $this->expectException(AllowedValueException::class);
        $values->forScript(['users.stauts_id']);
    }
}
