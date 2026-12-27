<?php

declare(strict_types=1);

namespace Tests\Atom\Permission;

use Atom\Permission\AssignedRole;
use Atom\Permission\AssignedRule;
use Atom\Permission\PermissionGrants;
use Atom\Permission\PermissionPattern;
use Atom\Permission\PermissionSheet;
use Atom\Permission\RoleBook;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Names, roles and the order in which permissions and refusals count.
 */
final class PermissionRulesTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function wrongNames(): iterable
    {
        foreach (['', '*', 'articles.*', 'Articles.edit', 'articles..edit', '.edit', 'edit.', 'a b', "a\n", 'a/b', '1a', 'zażółć', \str_repeat('a', 121)] as $name) {
            yield \var_export($name, true) => [$name];
        }
    }

    #[DataProvider('wrongNames')]
    public function testRefusesNamesThatAreNotOnePermission(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        PermissionPattern::assertName($name);
    }

    public function testPatternIncludesOnlyWhatIsInsideIt(): void
    {
        self::assertTrue(PermissionPattern::contains('*', 'articles.edit'));
        self::assertTrue(PermissionPattern::contains('articles.*', 'articles.edit.own'));
        self::assertTrue(PermissionPattern::contains('articles.*', 'articles.edit.*'));
        self::assertFalse(PermissionPattern::contains('articles.*', 'articles'));
        self::assertFalse(PermissionPattern::contains('articles.*', 'articlesmore.edit'));
        self::assertFalse(PermissionPattern::contains('articles.edit', 'articles.*'));
        self::assertSame(['shop.orders.edit', 'shop.orders.*', 'shop.*', '*'], PermissionPattern::including('shop.orders.edit'));
    }

    public function testRefusalWinsOverPermissionFromAnyRole(): void
    {
        $book = new RoleBook([
            'editor' => ['allow' => ['articles.*']],
            'suspended' => ['deny' => ['articles.delete']],
        ]);
        $grants = $book->grantsOf(['editor', 'suspended']);

        self::assertTrue($grants->decide('articles.edit')->isAllowed);
        self::assertFalse($grants->decide('articles.delete')->isAllowed);
        self::assertFalse($grants->decide('users.edit')->isAllowed);
        self::assertStringContainsString('suspended', $grants->decide('articles.delete')->reason);
    }

    public function testRoleInheritsRulesOfOthers(): void
    {
        $book = new RoleBook([
            'user' => ['allow' => ['comments.add']],
            'editor' => ['inherits' => ['user'], 'allow' => ['articles.edit']],
            'chief' => ['inherits' => ['editor'], 'deny' => ['comments.add']],
        ]);
        $grants = $book->grantsOf(['chief']);

        self::assertSame(['chief', 'editor', 'user'], $grants->roles);
        self::assertTrue($grants->decide('articles.edit')->isAllowed);
        self::assertFalse($grants->decide('comments.add')->isAllowed);
    }

    public function testSuperRoleMayDoEverythingAlsoWhenInherited(): void
    {
        $book = new RoleBook(['boss' => ['inherits' => ['super_admin'], 'deny' => ['*']]], ['super_admin']);

        self::assertTrue($book->grantsOf(['super_admin'])->decide('anything.at.all')->isAllowed);
        self::assertTrue($book->grantsOf(['boss'])->decide('anything')->isAllowed);
    }

    public function testUnknownRoleGivesNothing(): void
    {
        $grants = new RoleBook(['user' => ['allow' => ['*']]])->grantsOf(['other']);

        self::assertSame(['other'], $grants->roles);
        self::assertFalse($grants->decide('articles.edit')->isAllowed);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function wrongRoles(): iterable
    {
        yield 'circle' => [['a' => ['inherits' => ['b']], 'b' => ['inherits' => ['a']]], 'circle'];
        yield 'missing parent' => [['a' => ['inherits' => ['b']]], 'does not exist'];
        yield 'misspelt key' => [['a' => ['alow' => ['x']]], 'inherits, allow and deny'];
        yield 'not an array' => [['a' => 'articles.edit'], 'inherits, allow and deny'];
        yield 'wrong name' => [['Big Boss' => []], 'not a name of a role'];
        yield 'number as a name' => [[['allow' => []]], 'not a name of a role'];
        yield 'wrong pattern' => [['a' => ['allow' => ['articles.*.edit']]], 'not a name of a permission'];
    }

    /**
     * @param array<array-key, mixed> $roles
     */
    #[DataProvider('wrongRoles')]
    public function testRefusesRolesWithMistakes(array $roles, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new RoleBook($roles);
    }

    public function testConfigurationIsCheckedAgainstTheListOfPermissions(): void
    {
        $config = ['permissions' => ['articles.edit' => 'Editing', 'articles.add'], 'roles' => ['editor' => ['allow' => ['articles.*', 'articles.add', '*']]]];
        $book = RoleBook::fromConfig($config);
        self::assertSame(['articles.edit' => 'Editing', 'articles.add' => '', ...RoleBook::MANAGEMENT], $book->permissions);
        self::assertSame([], RoleBook::fromConfig([])->permissions);

        $config['roles']['editor']['allow'][] = 'artciles.edit';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('artciles.edit');
        RoleBook::fromConfig($config);
    }

    public function testListsMayBeWrittenAsText(): void
    {
        $book = RoleBook::fromConfig(['superRoles' => ' root, owner ', 'roles' => ['a' => ['allow' => 'x.y, x.z']]]);

        self::assertSame(['root', 'owner'], $book->superRoles);
        self::assertTrue($book->grantsOf(['a'])->decide('x.z')->isAllowed);
        self::assertSame([], RoleBook::fromConfig(['superRoles' => ''])->superRoles);
    }

    public function testAddedRulesNeverTakeAwayConfiguredOnes(): void
    {
        $book = new RoleBook(['a' => ['allow' => ['x'], 'deny' => ['y']]])->with(['a' => ['allow' => ['y', 'z']], 'b' => ['inherits' => ['a']]]);

        self::assertFalse($book->grantsOf(['b'])->decide('y')->isAllowed);
        self::assertTrue($book->grantsOf(['b'])->decide('x')->isAllowed);
        self::assertTrue($book->grantsOf(['b'])->decide('z')->isAllowed);
    }

    public function testRolesCountOnlyInTheirPlaceAndTime(): void
    {
        $book = new RoleBook(['mod' => ['allow' => ['posts.hide']], 'user' => ['allow' => ['posts.add']]]);
        $sheet = new PermissionSheet($book, [
            new AssignedRole('user'),
            new AssignedRole('mod', 'forum:3'),
            new AssignedRole('mod', 'forum:4', 1000),
        ], [new AssignedRule('posts.add', false, expiresAt: 500)]);

        self::assertFalse($sheet->grants('', 100)->decide('posts.hide')->isAllowed);
        self::assertTrue($sheet->grants('forum:3', 100)->decide('posts.hide')->isAllowed);
        self::assertFalse($sheet->grants('forum:33', 100)->decide('posts.hide')->isAllowed);
        self::assertTrue($sheet->grants('forum:4', 999)->decide('posts.hide')->isAllowed);
        self::assertFalse($sheet->grants('forum:4', 1000)->decide('posts.hide')->isAllowed);
        self::assertFalse($sheet->grants('', 499)->decide('posts.add')->isAllowed);
        self::assertTrue($sheet->grants('', 500)->decide('posts.add')->isAllowed);
        self::assertSame(500, $sheet->grants('forum:4', 100)->validUntil);
        self::assertSame(1000, $sheet->grants('forum:4', 700)->validUntil);
        self::assertNull($sheet->grants('forum:3', 700)->validUntil);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, list<string>, list<string>, bool}>
     */
    public static function comparedGrants(): iterable
    {
        yield 'the same' => [['a.x'], [], ['a.x'], [], true];
        yield 'nothing' => [[], [], [], [], true];
        yield 'wider' => [['a.*'], [], ['a.x', 'a.y'], [], true];
        yield 'narrower' => [['a.x'], [], ['a.*'], [], false];
        yield 'everything' => [['a.*'], [], ['*'], [], false];
        yield 'refused to the first' => [['a.*'], ['a.x'], ['a.x'], [], false];
        yield 'part refused to the first' => [['*'], ['a.x'], ['a.*'], [], false];
        yield 'refused to both' => [['*'], ['a.x'], ['a.*'], ['a.x'], true];
        yield 'refused wider to the other' => [['*'], ['a.x.y'], ['a.*'], ['a.x.*'], true];
        yield 'refused narrower to the other' => [['*'], ['a.x.*'], ['a.*'], ['a.x.y'], false];
        yield 'permission without effect' => [['b'], [], ['a.x'], ['a.*'], true];
    }

    /**
     * @param list<string> $allow
     * @param list<string> $deny
     * @param list<string> $otherAllow
     * @param list<string> $otherDeny
     */
    #[DataProvider('comparedGrants')]
    public function testComparesWhoMayDoMore(array $allow, array $deny, array $otherAllow, array $otherDeny, bool $covers): void
    {
        $grants = static fn(array $yes, array $no): PermissionGrants => new PermissionGrants([], \array_fill_keys($yes, ''), \array_fill_keys($no, ''));

        self::assertSame($covers, $grants($allow, $deny)->covers($grants($otherAllow, $otherDeny)));
    }

    /**
     * Compares `covers()` with asking about every single permission.
     */
    public function testComparisonAgreesWithSingleDecisions(): void
    {
        $patterns = ['*', 'a.*', 'a.x', 'a.x.*', 'a.x.y', 'b', 'b.*'];
        $names = ['a', 'a.x', 'a.x.y', 'a.x.z', 'a.w', 'a.w.w', 'b', 'b.x', 'c', 'c.d'];
        \mt_srand(7);
        $pick = static fn(): array => \array_fill_keys(\array_filter($patterns, static fn(): bool => \mt_rand(0, 3) === 0), 'x');
        for ($round = 0; $round < 5000; $round++) {
            $first = new PermissionGrants([], $pick(), $pick());
            $second = new PermissionGrants([], $pick(), $pick());
            $isMissing = \array_any($names, static fn(string $name): bool => $second->decide($name)->isAllowed && !$first->decide($name)->isAllowed);
            if ($first->covers($second)) {
                self::assertFalse($isMissing, \var_export([$first, $second], true));
            }
        }
        self::assertTrue(new PermissionGrants(isSuper: true)->covers(new PermissionGrants(isSuper: true)));
        self::assertFalse(new PermissionGrants([], ['*' => ''])->covers(new PermissionGrants(isSuper: true)));
    }

    public function testListInAPlaceOfOneRoleIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RoleBook::fromConfig(['guestRole' => ['guest', 'user']]);
    }
}
