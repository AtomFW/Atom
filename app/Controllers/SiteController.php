<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\LoginForm;
use App\Models\User;
use Atom\Atom;
use Atom\Config\Settings;
use Atom\Controller;
use Atom\HttpFoundation\Request;
use Atom\HttpFoundation\Response;
use Atom\Modules\Upload\BrowserUploadManager;
use Atom\Modules\Upload\Upload;
use Atom\Modules\UserAuth\Middlewares\AuthMiddleware;
use Atom\Modules\WebPush\PushSubscriptionStore;
use Atom\Modules\WebPush\WebPush;
use Atom\Modules\WebPush\WebPushAdapter;
use InvalidArgumentException;
use Minishlink\WebPush\MessageSentReport;

final class SiteController extends Controller
{
    public function __construct()
    {
        $this->registerMiddleware(new AuthMiddleware([
            'profile',
            'uploads',
            'uploadsMulti',
            'upload',
            'uploadMulti',
            'webPush',
            'subscribe',
            'push',
        ]));
    }

    public function home(): string
    {
        return $this->render('home', [
            'name' => 'The Atom!',
            'title' => 'The Atom Start!',
        ]);
    }

    public function login(Request $request, Response $response): string
    {
        $loginForm = new LoginForm();
        if ($request->isPost()) {
            $request->fillModel($loginForm);
            if ($loginForm->validate() && $loginForm->login()) {
                $response->redirect(Atom::$ROOT_URI);
                return '';
            }
        }

        $this->setLayout('auth');
        return $this->render('login', [
            'model' => $loginForm,
        ]);
    }

    public function register(Request $request, Response $response): string
    {
        $registerModel = new User();
        if ($request->isPost()) {
            $request->fillModel($registerModel);
            if ($registerModel->validate() && $registerModel->save()) {
                Atom::$app->session?->setFlash('success', 'Thanks for registering');
                $response->redirect(Atom::$ROOT_URI);
                return 'Show success page';
            }
        }

        $this->setLayout('auth');
        return $this->render('register', [
            'model' => $registerModel,
        ]);
    }

    public function logout(Request $request, Response $response): string
    {
        Atom::$app->account?->logout();
        $response->redirect(Atom::$ROOT_URI);
        return '';
    }

    public function contact(): string
    {
        return $this->render('contact');
    }

    public function profile(): string
    {
        return $this->render('profile');
    }

    public function profileWithId(Request $request, Response $response): string
    {
        $response->setHeader('Content-Type', 'application/json; charset=utf-8');
        return (string) \json_encode([
            'body' => $request->getBody(),
            'routeParams' => $request->getRouteParams(),
        ], \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT);
    }

    public function uploads(Request $request): string
    {
        return $this->render('upload');
    }

    public function uploadsMulti(Request $request): string
    {
        return $this->render('uploadMulti');
    }

    public function upload(Request $request, Response $response): string
    {
        $uploader = self::uploader(['max_files' => 5]);
        $result = $uploader->uploadMultipleFromField('file', [
            'title' => Settings::of($request->getBody())->string('title', 'No Title'),
        ], $request->getFiles());

        return self::json($response, BrowserUploadManager::withoutServerPaths($result));
    }

    public function uploadMulti(Request $request, Response $response): string
    {
        $uploader = self::uploader(['chunk_size' => 100 * 1024]);
        $query = Settings::of($request->getQueryParams());
        $post = $request->getBody();
        $sent = Settings::of($post);
        $uploadId = $sent->string('upload_id');
        $title = \trim($sent->string('title'));

        $payload = match ($query->string('action')) {
            'start' => $uploader->startChunkSession(
                $sent->string('filename', 'file.bin'),
                $sent->int('total_size'),
                $sent->int('total_chunks'),
                $title === '' ? [] : ['title' => $title],
            ),
            'chunk' => $uploader->saveChunkFromRequest($uploadId, $post, $request->getFiles()),
            'finalize' => $uploader->finalizeChunk($uploadId),
            'pause' => $uploader->pause($uploadId),
            'resume' => $uploader->resume($uploadId),
            'cancel' => $uploader->cancel($uploadId),
            'status' => $uploader->status($query->string('upload_id')),
            default => ['ok' => false, 'error' => 'Unknown action.'],
        };

        return self::json($response, BrowserUploadManager::withoutServerPaths($payload));
    }

    public function subscribe(Request $request, Response $response): string
    {
        $data = \json_decode($request->getRawBody(), true);
        if (!\is_array($data)) {
            return self::json($response, ['success' => false, 'error' => 'Invalid JSON'], 400);
        }

        try {
            self::subscriptions()->add(self::currentUserId(), $data);
        } catch (InvalidArgumentException $e) {
            return self::json($response, ['success' => false, 'error' => $e->getMessage()], 422);
        }

        return self::json($response, ['success' => true]);
    }

    /**
     * Sends a test message to the browsers of the signed-in user.
     */
    public function push(Request $request, Response $response): string
    {
        $store = self::subscriptions();
        $subscriptions = $store->ofOwner(self::currentUserId());
        if ($subscriptions === []) {
            return self::json($response, ['success' => false, 'error' => 'No subscriptions registered.'], 404);
        }

        $webPush = atom_module(WebPush::class)->sender();
        foreach ($subscriptions as $subscription) {
            $webPush->queueText(
                WebPushAdapter::subscription($subscription),
                'Push it works 🚀',
                'This is a test notification (web push).',
                ['url' => 'https://example.com'],
            );
        }

        $sent = 0;
        $failed = 0;
        foreach ($webPush->flush() as $report) {
            if (!$report instanceof MessageSentReport) {
                continue;
            }
            if ($report->isSuccess()) {
                $sent++;
                continue;
            }

            $failed++;
            // The reason may describe the internal network, so it goes to the log and not to the browser.
            Atom::$app->log->warning('A push message was not delivered.', ['reason' => $report->getReason()]);
            if ($report->isSubscriptionExpired()) {
                $store->removeEndpoint($report->getEndpoint());
            }
        }

        return self::json($response, ['success' => $failed === 0, 'sent' => $sent, 'failed' => $failed]);
    }

    public function webPush(): string
    {
        return $this->render('webPush');
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function uploader(array $options): BrowserUploadManager
    {
        return atom_module(Upload::class)->receiver([
            'max_file_size' => 20 * 1024 * 1024,
            'max_total_size' => 50 * 1024 * 1024,
            'allowed_extensions' => ['jpg', 'jpeg', 'png', 'pdf', 'zip'],
            'allowed_mime_types' => ['image/jpeg', 'image/png', 'application/pdf', 'application/zip'],
            ...$options,
        ]);
    }

    private static function subscriptions(): PushSubscriptionStore
    {
        return atom_module(WebPush::class)->subscriptions();
    }

    private static function currentUserId(): string
    {
        $user = Atom::$app->session?->get('user');

        return \is_scalar($user) ? (string) $user : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(Response $response, array $data, int $status = 200): string
    {
        $response->statusCode($status);
        $response->setHeader('Content-Type', 'application/json; charset=utf-8');

        return \json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR);
    }
}
