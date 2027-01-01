<?php

declare(strict_types=1);

namespace Dskripchenko\LaravelAdminBoard;

use Composer\InstalledVersions;
use Dskripchenko\LaravelAdmin\Admin;
use Dskripchenko\LaravelAdmin\Permission\ItemPermission;
use Dskripchenko\LaravelAdmin\Plugin\AdminPlugin;
use Dskripchenko\LaravelAdmin\Plugin\ProvidesApi;
use Dskripchenko\LaravelAdminBoard\Http\BoardController;
use Dskripchenko\LaravelAdminBoard\Realtime\BoardRealtime;
use Dskripchenko\LaravelAdminBoard\Resources\BoardResource;
use Dskripchenko\LaravelAdminBoard\Screens\BoardScreen;
use Dskripchenko\LaravelAdminBoard\Widgets\BoardWidget;
use Illuminate\Routing\Middleware\ThrottleRequests;

final class AdminBoardPlugin implements AdminPlugin, ProvidesApi
{
    public function name(): string
    {
        return 'board';
    }

    public function version(): string
    {
        return InstalledVersions::getPrettyVersion('dskripchenko/laravel-admin-board') ?? 'dev';
    }

    public function register(): void {}

    /**
     * `/api/admin/board_sync/{snapshot,batches,poll,presence}`, with the board
     * named in the body.
     *
     * A board open in a tab reports the cursor up to ten times a second and
     * polls, which would spend the panel's request limit (`admin.api.throttle`,
     * shared by everything a person does in the panel) within a minute and leave
     * the rest of the panel answering 429. So the controller drops that limit and
     * takes its own, `admin-board.throttle`, counted apart. The string dropped
     * must be the one AdminApi puts in its global middleware.
     *
     * @return array<string, array<string, mixed>>
     */
    public function apiControllers(): array
    {
        $limit = config('admin-board.throttle', '1800,1');
        $post = ['method' => ['post']];

        return [
            'board_sync' => [
                'controller' => BoardController::class,
                'exclude-middleware' => [ThrottleRequests::class.':'.(string) config('admin.api.throttle', '240,1')],
                'middleware' => is_string($limit) && $limit !== '' ? [ThrottleRequests::class.':'.$limit.',admin-board'] : [],
                'actions' => [
                    'snapshot' => $post,
                    'batches' => $post,
                    'poll' => $post,
                    'presence' => $post,
                ],
            ],
        ];
    }

    public function boot(Admin $admin): void
    {
        $admin->resources([BoardResource::class]);
        $admin->screen(BoardScreen::class);
        if (config('admin-board.widget.board') !== null) {
            $admin->widgets([BoardWidget::class]);
        }

        // Source strings: core translates them per request.
        $admin->permissions(ItemPermission::group('Доски')
            ->addPermission(Permissions::VIEW, 'Доски: просмотр')
            ->addPermission(Permissions::EDIT, 'Доски: рисование на доске')
            ->addPermission(Permissions::CREATE, 'Доски: создание')
            ->addPermission(Permissions::UPDATE, 'Доски: переименование')
            ->addPermission(Permissions::DELETE, 'Доски: удаление'));

        app(BoardRealtime::class)->registerChannel();
    }
}
