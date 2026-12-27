<?php

declare(strict_types=1);

namespace App\Models;

use Atom\Atom;
use Atom\Language\FrameworkText;
use Atom\Model;
use Atom\User\LoginThrottle;
use Atom\User\PasswordConfirmation;
use Atom\User\PasswordHasher;

final class LoginForm extends Model
{
    public string $email = '';
    public string $password = '';

    /**
     * @return array<int|string, string>
     */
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
    public function rules(): array
    {
        return [
            'email' => [self::RULE_REQUIRED, self::RULE_EMAIL],
            'password' => [self::RULE_REQUIRED],
        ];
    }

    #[\Override]
    public function labels(): array
    {
        return [
            'email' => 'Your Email address',
            'password' => 'Password',
        ];
    }

    public function login(): bool
    {
        $throttle = LoginThrottle::fromConfig();
        $address = Atom::$app->currentRequest()->getClientIp(trustProxy: true);
        if (!$throttle->allows($this->email, $address)) {
            $this->addError('email', FrameworkText::get(
                'login.throttled',
                'Too many attempts. Try again in {minutes} minutes.',
                ['minutes' => $throttle->minutes()],
            ));
            return false;
        }

        $user = User::findOne(['email' => $this->email]);
        $hasher = PasswordHasher::fromConfig();
        $isCorrect = $hasher->verify($this->password, $user instanceof User ? $user->password : '');

        // One message for both cases, so nobody can check which addresses have an account.
        if (!$user instanceof User || !$isCorrect) {
            $this->addError('password', FrameworkText::get('login.wrong', 'The email address or password is incorrect'));
            return false;
        }

        $throttle->succeeded($this->email, $address);
        if (!$user->isAllowedToSignIn()) {
            $this->addError('email', FrameworkText::get('login.inactive', 'This account is not active'));
            return false;
        }

        if ($hasher->needsRehash($user->password)) {
            User::updateWhere(['password_hash' => $hasher->hash($this->password)], ['id' => $user->id]);
        }

        if (Atom::$app->account === null || !Atom::$app->account->login($user)) {
            return false;
        }
        PasswordConfirmation::forApplication(Atom::$app)->remember();

        return true;
    }
}
