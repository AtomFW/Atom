<?php

declare(strict_types=1);

namespace App\Models;

use Atom\Atom;
use Atom\Structure\Cast;
use Atom\User\PasswordHasher;
use Atom\User\UserModel;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class User extends UserModel
{
    /** Every other status, also one added later, keeps the person out. */
    private const array STATUSES_THAT_SIGN_IN = ['active', 'pending_verification'];

    public int $id = 0;
    public int $isOnline = 1;
    public string $username = '';
    public string $email = '';
    public string $firstName = '';
    public string $lastName = '';
    public string $country = 'PL';
    public string $language = 'pl';
    public ?int $accountTypeId = null;
    public ?int $roleId = null;
    public ?int $statusId = null;
    public int $avatarUri = 65;
    public int $registrationIpId = 1;
    public int $lastLoginIpId = 1;
    public string $createdAt = '';

    #[Cast('datetime')]
    public string $updatedAt = '';

    #[Cast('datetime')]
    public string $lastActiveAt = '';

    #[Cast('datetime')]
    public string $lastLoginAt = '';

    public string $password = '';
    public string $passwordConfirm = '';

    #[Cast('datetime')]
    public string $passwordHash = '';

    #[Cast('sql_bin_to_uuid', 'ignore')]
    public string $userUuid = '';

    public ?string $usernameView = '';
    public ?string $emailTwo = '';
    public ?string $gender = '';
    public ?string $phone = '';
    public ?string $phoneVerified = '';
    public ?string $twoFactorEnabled = '';
    public ?string $dateOfBirth = '';
    public ?string $activeSessions = '';

    #[Cast('datetime')]
    public ?string $metadata = '';

    #[\Override]
    public static function tableName(): string
    {
        return 'users';
    }

    /**
     * @return array<string, array<int, string>>
     */
    #[\Override]
    public static function attributesTypes(): array
    {
        return [
            'id' => ['int', 'ignore'],
            'createdAt' => ['datetime', 'ignore'],
            'updatedAt' => ['datetime', 'ignore'],
            'lastActiveAt' => ['datetime'],
            'lastLoginAt' => ['datetime'],
            'userUuid' => ['sql_bin_to_uuid', 'ignore'],
        ];
    }

    #[\Override]
    public static function allowedDefaults(): array
    {
        return ['accountTypeId' => 'private', 'roleId' => 'user', 'statusId' => 'active'];
    }

    /**
     * @return array<int|string, string>
     */
    #[\Override]
    public static function attributes(): array
    {
        return [
            'id',
            'userUuid',
            'isOnline',
            'username',
            'email',
            'firstName',
            'lastName',
            'country',
            'language',
            'accountTypeId',
            'roleId',
            'statusId',
            'avatarUri',
            'registrationIpId',
            'lastLoginIpId',
            'createdAt',
            'updatedAt',
            'lastActiveAt',
            'lastLoginAt',
            'password' => 'password_hash',
        ];
    }

    #[\Override]
    public function labels(): array
    {
        return [
            'username' => 'Nick name',
            'firstName' => 'First name',
            'lastName' => 'Last name',
            'email' => 'Email',
            'password' => 'Password',
            'passwordConfirm' => 'Password Confirm',
        ];
    }

    #[\Override]
    public function rules(): array
    {
        return [
            'username' => [
                self::RULE_REQUIRED,
                [self::RULE_MIN, 'min' => 8],
                [self::RULE_UNIQUE, 'class' => self::class],
            ],
            'firstName' => [self::RULE_REQUIRED],
            'lastName' => [self::RULE_REQUIRED],
            'email' => [
                self::RULE_REQUIRED,
                self::RULE_EMAIL,
                [self::RULE_UNIQUE, 'class' => self::class],
            ],
            'password' => [self::RULE_REQUIRED, [self::RULE_MIN, 'min' => 8]],
            'passwordConfirm' => [[self::RULE_MATCH, 'match' => 'password']],
        ];
    }

    /**
     * Returns false with a message in `errors`, when somebody else took the name or the address after `validate()`.
     */
    #[\Override]
    public function save(): bool
    {
        $typedPassword = $this->password;
        $this->password = PasswordHasher::fromConfig()->hash($this->password);

        $nowSql = Atom::$app->datetime->now()->toSQL();
        $this->createdAt = $nowSql;
        $this->updatedAt = $nowSql;
        $this->lastActiveAt = $nowSql;
        $this->lastLoginAt = $nowSql;

        try {
            return parent::save();
        } catch (UniqueConstraintViolationException $e) {
            $this->password = $typedPassword;
            if ($this->validate()) {
                throw $e;
            }

            return false;
        }
    }

    #[\Override]
    public function passwordHash(): string
    {
        return $this->password;
    }

    #[\Override]
    public function isAllowedToSignIn(): bool
    {
        return allowed('users.status_id')->is($this->statusId, ...self::STATUSES_THAT_SIGN_IN);
    }

    #[\Override]
    public function getDisplayName(): string
    {
        return $this->firstName . ' ' . $this->lastName;
    }
}
