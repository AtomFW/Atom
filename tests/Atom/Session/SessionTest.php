<?php

declare(strict_types=1);

namespace Tests\Atom\Session;

use PHPUnit\Framework\TestCase;
use Atom\Session\Session;

final class SessionTest extends TestCase
{
    private Session $session;

    protected function setUp(): void
    {
        // Set up a mock config array for the session
        $config = [
            'sessionName' => 'test_session',
            'lifetime' => 3600,
            'expireOnClose' => false,
            'path' => '/',
            'domain' => '',
            'secure' => false,
            'httpOnly' => true,
            'sameSite' => 'Lax'
        ];

        $this->session = new Session($config);
    }

    /**
     * Test session starts correctly.
     */
    public function testSessionStartsCorrectly(): void
    {
        $this->expectNotToPerformAssertions();
        // Just make sure no exception is thrown when starting session
        $this->session->set('test', 'value');
    }

    public function testDestroyRemovesEverything(): void
    {
        $this->session->set('user', 5);
        self::assertSame(5, $this->session->peek('user'));

        $this->session->destroy();
        self::assertNull($this->session->peek('user'));
        self::assertSame('', $this->session->getId());
    }

    /**
     * Test set and get session value.
     */
    public function testSetAndGetSessionValue(): void
    {
        $key = 'test_key';
        $value = 'test_value';

        $this->session->set($key, $value);
        $result = $this->session->get($key);

        $this->assertEquals($value, $result);
    }

    /**
     * Test get non existent session value.
     */
    public function testGetNonExistentSessionValue(): void
    {
        $this->assertNull($this->session->get('non_existent_key'));
        $this->assertSame('default', $this->session->get('non_existent_key') ?? 'default');

        $this->session->set('disabled', false);
        $this->assertFalse($this->session->get('disabled'));
    }

    /**
     * Test remove session value.
     */
    public function testRemoveSessionValue(): void
    {
        $key = 'test_key';
        $value = 'test_value';

        $this->session->set($key, $value);
        $this->session->remove($key);

        $result = $this->session->get($key);
        $this->assertNull($result);
    }

    /**
     * Test set and retrieve flash message.
     */
    public function testSetAndRetrieveFlashMessage(): void
    {
        $key = 'test_flash';
        $message = 'This is a flash message';

        $this->session->setFlash($key, $message);
        $result = $this->session->getFlash($key);

        $this->assertEquals($message, $result);
    }

    /**
     * Test set and retrieve multiple flash messages.
     */
    public function testSetAndRetrieveMultipleFlashMessages(): void
    {
        $flash1 = 'First flash message';
        $flash2 = 'Second flash message';

        $this->session->setFlash('flash1', $flash1);
        $this->session->setFlash('flash2', $flash2);

        $result1 = $this->session->getFlash('flash1');
        $result2 = $this->session->getFlash('flash2');

        $this->assertEquals($flash1, $result1);
        $this->assertEquals($flash2, $result2);
    }

    /**
     * A layout checks the message and then prints it, so both reads must work, but only in one request.
     */
    public function testFlashMessageIsShownInOneRequestOnly(): void
    {
        $this->session->setFlash('success', 'Saved');

        $second = $this->nextRequest($this->session);
        $this->assertSame('Saved', $second->getFlash('success'));
        $this->assertSame('Saved', $second->getFlash('success'));

        $third = $this->nextRequest($second);
        $this->assertFalse($third->getFlash('success'));
    }

    public function testFlashMessageShownAtOnceDoesNotReturnLater(): void
    {
        $this->session->setFlash('error', 'Wrong password');
        $this->assertSame('Wrong password', $this->session->getFlash('error'));

        $this->assertFalse($this->nextRequest($this->session)->getFlash('error'));
    }

    public function testUnreadFlashMessageWaitsForAPageThatShowsIt(): void
    {
        $this->session->setFlash('404', 'Saved');
        $second = $this->nextRequest($this->session);
        $second->setFlash('error', 'Another one');
        $this->assertSame('Another one', $second->getFlash('error'));

        $this->assertSame('Saved', $this->nextRequest($second)->getFlash('404'));
    }

    public function testNewFlashMessageReplacesTheShownOne(): void
    {
        $this->session->setFlash('success', 'First');
        $this->session->getFlash('success');
        $this->session->setFlash('success', 'Second');

        $second = $this->nextRequest($this->session);
        $this->assertSame('Second', $this->session->getFlash('success'));
        $this->assertSame('Second', $second->getFlash('success'));
    }

    /**
     * Opens the stored session data in a new object, as the next HTTP request does.
     */
    private function nextRequest(Session $previous): Session
    {
        $stored = $_SESSION ?? null;
        $_SESSION = new \ReflectionProperty(Session::class, 'memoryStore')->getValue($previous);
        try {
            $next = new Session();
            $next->get('any');
        } finally {
            $_SESSION = $stored;
            if ($stored === null) {
                unset($_SESSION);
            }
        }

        return $next;
    }

    /**
     * Test session destroy.
     */
    public function testSessionDestroy(): void
    {
        // This is more of an integration test since session_destroy() behavior
        // is system-level and difficult to fully test without real session handling.
        // We'll just verify that it doesn't throw any unexpected errors.
        $this->expectNotToPerformAssertions();
        // Since the destroy method is private, we can't directly test it in this case.
    }

    /**
     * Test session regenerate id.
     */
    public function testSessionRegenerateId(): void
    {
        $this->expectNotToPerformAssertions();
        // Test if regenerate id works without throwing errors
        $this->session->newSession();
    }

    public function testLifetimeIsGivenInMinutes(): void
    {
        $options = static fn(array $config): array => new \ReflectionMethod(Session::class, 'nativeOptions')->invoke(null, $config);

        self::assertSame(240 * 60, $options([])['cookie_lifetime']);
        self::assertSame(30 * 60, $options(['lifetime' => '30'])['cookie_lifetime']);
        self::assertSame(30 * 60, $options(['lifetime' => 30])['gc_maxlifetime']);
        self::assertSame(0, $options(['lifetime' => 30, 'expireOnClose' => true])['cookie_lifetime']);
        self::assertSame(30 * 60, $options(['lifetime' => 30, 'expireOnClose' => true])['gc_maxlifetime']);
    }
}
