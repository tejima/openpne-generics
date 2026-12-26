<?php

namespace App\Features\Priv8Manager\Power;

use App\Features\Priv8Manager\ManagerRefused;
use App\Models\Member;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * priv8: 画面のボタンを押したときと同じ処理（ルート）を、ある人として、アプリの中で動かす（manager-power）。
 * 入力の決まり・通知・記録は画面とまったく同じになる。いま処理しているリクエスト・ログイン・セッションは、終わったら元に戻す。
 */
final class ScreenRunner
{
    /** 鍵・本人確認・決済・ファイルの受け取りは、会話から動かさない（中身が会話に残る・本人の確かめが要る） */
    private const NEVER = '/^(login|logout|register|password|passkey|two-factor|member\.(reauth|admin_entry)|member\.config\.(password|email|mfa|passkeys|ai\.tokens|connections|withdrawal)'
        .'|priv8\.tickets\.(purchase|refund|three_d_secure)|push\.|upload_file|livewire|default-livewire|filament|admin)/';

    /** 会話から動かしてよい操作か */
    public static function allowed(string $name): bool
    {
        return preg_match(self::NEVER, $name) !== 1;
    }

    /**
     * @param  array<string, int|string>  $params
     * @param  array<string, mixed>  $input
     *
     * @throws ManagerRefused
     */
    public function run(string $name, array $params, array $input, Member $as): void
    {
        /** @var Router $outer */
        $outer = app('router');
        $route = $outer->getRoutes()->getByName($name);
        $method = $route === null ? null : (array_values(array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']))[0] ?? null);
        if ($route === null || $method === null || ! self::allowed($name)) {
            throw new ManagerRefused('その操作は、会話からはできません。画面から行ってください。');
        }

        [$request, $guard] = [app('request'), Auth::guard('member')];
        $user = $guard->user();
        /** @var Session $session */
        $session = app('session')->driver();
        $kept = $session->all();
        $inner = Request::create(route($name, $params), $method, $input, server: ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => $request->ip() ?? '127.0.0.1']);
        $inner->setLaravelSession($session);
        $inner->setUserResolver(fn () => $as);

        $router = clone $outer;
        $router->middlewareGroup('web', [SubstituteBindings::class]);
        try {
            $session->flush();
            // その人がログインしたわけではないので、最終ログインを書かせない（RecordLastLogin は、今日の印があれば書かない）
            $as->setAttribute('last_login_at', now())->syncOriginalAttribute('last_login_at');
            $guard->setUser($as);
            app()->instance('router', $router);
            app()->instance('request', $inner);
            $response = $router->dispatch($inner);
            $this->check($response, $session);
        } catch (ValidationException $e) {
            throw new ManagerRefused((string) collect($e->errors())->flatten()->first());
        } catch (HttpExceptionInterface|ModelNotFoundException|AuthorizationException) {
            throw new ManagerRefused('画面でもできない操作でした。相手がもう無いか、いまの状態ではできません。');
        } finally {
            app()->instance('router', $outer);
            app()->instance('request', $request);
            $session->flush();
            $session->put($kept);
            $user === null ? $guard->forgetUser() : $guard->setUser($user);
        }
    }

    /** @throws ManagerRefused */
    private function check(Response $response, Session $session): void
    {
        $errors = $session->get('errors');
        $first = $errors === null ? $session->get('error') : ($errors instanceof MessageBag ? $errors->first() : $errors->getBag('default')->first());
        if (is_string($first) && $first !== '') {
            throw new ManagerRefused($first);
        }
        if ($response->getStatusCode() >= 400) {
            $message = json_decode((string) $response->getContent(), true)['message'] ?? null;
            throw new ManagerRefused(is_string($message) && $message !== '' ? $message : '画面でもできない操作でした。');
        }
    }
}
