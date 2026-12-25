<?php

declare(strict_types=1);

namespace Tests\Atom\Security;

use App\Models\User;
use Atom\DataBase\DbModel;
use Atom\HttpFoundation\Request;
use Atom\Model;
use PHPUnit\Framework\TestCase;

final class ArticleRecord extends DbModel
{
    public string $title = '';
    public string $summary = '';
    public int $ownerId = 1;

    #[\Override]
    public static function tableName(): string
    {
        return 'articles';
    }

    #[\Override]
    public function rules(): array
    {
        return ['title' => [self::RULE_REQUIRED]];
    }

    #[\Override]
    public function form(): array
    {
        return ['base' => ['outer' => ['type' => 'div']], 'summary' => ['rows' => 3]];
    }
}

final class ContactForm extends Model
{
    public string $topic = '';
    public string $phone = '';
}

/**
 * A visitor must not be able to set properties that the form does not contain.
 */
final class MassAssignmentTest extends TestCase
{
    private const array ATTACK = [
        'username' => 'attacker1',
        'email' => 'attacker@example.com',
        'password' => 'Password#1',
        'passwordConfirm' => 'Password#1',
        'roleId' => '44',
        'accountTypeId' => '44',
        'statusId' => '44',
        'id' => '1',
        'userUuid' => 'x',
        'errors' => ['email' => ['fake']],
    ];

    public function testRegistrationFormCannotSetTheRoleOfTheAccount(): void
    {
        foreach (['form' => $this->formRequest(self::ATTACK), 'json' => $this->jsonRequest(self::ATTACK)] as $kind => $request) {
            $user = $request->fillModel(new User());
            $this->assertOnlyFormFieldsWereSet($user, $kind);
        }

        $this->assertOnlyFormFieldsWereSet(new User()->loadData(self::ATTACK), 'loadData');
    }

    public function testDatabaseModelAcceptsFieldsWithRulesAndFieldsOfTheForm(): void
    {
        $article = new ArticleRecord()->loadData([
            'title' => 'Atom', 'summary' => 'Short', 'ownerId' => '7', 'base' => 'x', 'errors' => ['title' => ['fake']],
        ]);

        self::assertSame(['summary', 'title'], $article->fillable());
        self::assertSame('Atom', $article->title);
        self::assertSame('Short', $article->summary);
        self::assertSame(1, $article->ownerId);
        self::assertSame([], $article->errors);
    }

    public function testFormModelStillAcceptsFieldsWithoutRulesButNeverItsErrors(): void
    {
        $form = new ContactForm()->loadData(['topic' => 'Hi', 'phone' => '123', 'errors' => ['topic' => ['fake']]]);

        self::assertSame('Hi', $form->topic);
        self::assertSame('123', $form->phone);
        self::assertSame([], $form->errors);
    }

    private function assertOnlyFormFieldsWereSet(User $user, string $message): void
    {
        $fresh = new User();
        self::assertSame('attacker1', $user->username, $message);
        self::assertSame('Password#1', $user->password, $message);
        self::assertSame(
            [$fresh->roleId, $fresh->accountTypeId, $fresh->statusId, $fresh->id, $fresh->userUuid, []],
            [$user->roleId, $user->accountTypeId, $user->statusId, $user->id, $user->userUuid, $user->errors],
            $message,
        );
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function formRequest(array $fields): Request
    {
        return Request::create(post: $fields, server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register']);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function jsonRequest(array $fields): Request
    {
        return Request::create(
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register', 'CONTENT_TYPE' => 'application/json'],
            rawBody: \json_encode($fields, \JSON_THROW_ON_ERROR),
        );
    }
}
