<?php

declare(strict_types=1);

namespace Dskripchenko\LaravelAdminBoard\Http;

use Dskripchenko\LaravelAdmin\Panel\Panels;
use Dskripchenko\LaravelAdminBoard\Access\BoardAccess;
use Dskripchenko\LaravelAdminBoard\Models\Board;
use Dskripchenko\LaravelAdminBoard\Realtime\BoardRealtime;
use Dskripchenko\LaravelAdminBoard\Support\BoardUser;
use Dskripchenko\LaravelAdminBoard\Sync\BatchRejected;
use Dskripchenko\LaravelAdminBoard\Sync\BoardServer;
use Dskripchenko\LaravelAdminBoard\Sync\PresenceStore;
use Dskripchenko\LaravelApi\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use stdClass;

/**
 * The board API of the contract between the core's board layout and this
 * pack: the `board_sync` controller of the panel's API, served through
 * AdminBoardPlugin::apiControllers(). The body is JSON, the answers are in the
 * panel's envelope `{ success, payload }`, and the board is named in the body
 * (the layout's `params` add it to every request):
 *
 * | Action     | Body                                            | Payload                                    |
 * |------------|-------------------------------------------------|--------------------------------------------|
 * | `snapshot` | `{ board }`                                     | `{ board, seq }`                           |
 * | `batches`  | `{ board, client, cseq, ops }`                  | `{ seq }`; 403 without edit; 422 limits    |
 * | `poll`     | `{ board, after }`                              | `{ batches }`; 410 when `after` is too old |
 * | `presence` | `{ board, client, cursor?, selection? }`        | `{ presence }`                             |
 */
final class BoardController extends ApiController
{
    /**
     * @input integer $board The board's id.
     *
     * @output object $payload
     * @output object $payload.board The board: its objects and its meta.
     * @output integer $payload.seq The number of the last batch the snapshot holds.
     *
     * @security AdminSession
     *
     * @response 200 {SuccessResponse}
     * @response 403 {ForbiddenErrorResponse} The person may not see the board
     * @response 404 {NotFoundErrorResponse} There is no such board
     */
    public function snapshot(Request $request): JsonResponse
    {
        $model = $this->board($request, edit: false);
        if ($model instanceof JsonResponse) {
            return $model;
        }

        return $this->success(BoardServer::fromConfig()->snapshot($model));
    }

    /**
     * @input integer $board The board's id.
     * @input string $client The id of the client that sends the batch.
     * @input integer $cseq The client's own number of the batch, for spotting a resend.
     * @input array $ops The operations of the batch, at most 500.
     *
     * @output object $payload
     * @output integer $payload.seq The number the server gave the batch (a resend gets the same).
     *
     * @security AdminSession
     *
     * @response 200 {SuccessResponse}
     * @response 403 {ForbiddenErrorResponse} The person may not see the board or may not draw on it
     * @response 404 {NotFoundErrorResponse} There is no such board
     * @response 422 The batch is malformed or over the limits (errorKey invalid_batch or batch_rejected)
     */
    public function batches(Request $request, BoardRealtime $realtime): JsonResponse
    {
        $model = $this->board($request, edit: true);
        if ($model instanceof JsonResponse) {
            return $model;
        }
        $body = self::body($request);
        $client = $body->client ?? null;
        $cseq = $body->cseq ?? null;
        if (! is_string($client) || ! is_int($cseq)) {
            return $this->fail('invalid_batch', 'A batch is { client, cseq, ops }', 422);
        }

        try {
            $received = BoardServer::fromConfig()->receive($model, $client, $cseq, $body->ops ?? null, BoardUser::of(self::user())['id']);
        } catch (BatchRejected $e) {
            return $this->fail('batch_rejected', $e->getMessage(), 422);
        }
        if ($received->fresh) {
            $realtime->batch($model, $received->batch);
        }

        return $this->success(['seq' => $received->seq]);
    }

    /**
     * @input integer $board The board's id.
     * @input integer ?$after The number of the last batch the client has (0 when absent).
     *
     * @output object $payload
     * @output array $payload.batches The batches after that number, in order.
     *
     * @security AdminSession
     *
     * @response 200 {SuccessResponse}
     * @response 403 {ForbiddenErrorResponse} The person may not see the board
     * @response 404 {NotFoundErrorResponse} There is no such board
     * @response 410 The batches after that number are no longer kept, so the client reloads the snapshot (errorKey too_old)
     * @response 422 The number is not an integer (errorKey invalid_poll)
     */
    public function poll(Request $request): JsonResponse
    {
        $model = $this->board($request, edit: false);
        if ($model instanceof JsonResponse) {
            return $model;
        }
        $after = self::body($request)->after ?? 0;
        if (! is_int($after)) {
            return $this->fail('invalid_poll', 'after is the number of the last batch the client has', 422);
        }
        $batches = BoardServer::fromConfig()->since($model, $after);
        if ($batches === null) {
            return $this->fail('too_old', 'The batches after this number are no longer kept: reload the board', 410);
        }

        return $this->success(['batches' => $batches]);
    }

    /**
     * @input integer $board The board's id.
     * @input string $client The id of the client, at most 64 characters.
     * @input object ?$cursor Where the pointer is, `{ x, y }`, or null when it left.
     * @input array ?$selection The ids of the selected objects, at most 1000.
     *
     * @output object $payload
     * @output array $payload.presence Everyone seen in the last 30 seconds.
     *
     * @security AdminSession
     *
     * @response 200 {SuccessResponse}
     * @response 403 {ForbiddenErrorResponse} The person may not see the board
     * @response 404 {NotFoundErrorResponse} There is no such board
     * @response 422 The client id is missing or too long (errorKey invalid_presence)
     */
    public function presence(Request $request, BoardRealtime $realtime): JsonResponse
    {
        $model = $this->board($request, edit: false);
        if ($model instanceof JsonResponse) {
            return $model;
        }
        $body = self::body($request);
        $client = $body->client ?? null;
        if (! is_string($client) || $client === '' || strlen($client) > 64) {
            return $this->fail('invalid_presence', 'Presence is { client, user, cursor?, selection? }', 422);
        }

        // Who it is comes from the session, not from the body.
        $user = BoardUser::of(self::user());
        $entry = ['client' => $client, 'user' => $user['id'], 'name' => $user['name'], 'color' => $user['color']];
        $cursor = $body->cursor ?? null;
        if ($cursor instanceof stdClass && is_numeric($cursor->x ?? null) && is_numeric($cursor->y ?? null)) {
            $entry['cursor'] = ['x' => $cursor->x + 0, 'y' => $cursor->y + 0];
        } elseif (property_exists($body, 'cursor') && $cursor === null) {
            $entry['cursor'] = null;
        }
        $selection = $body->selection ?? null;
        if (is_array($selection)) {
            $entry['selection'] = array_values(array_slice(array_filter($selection, static fn (mixed $id): bool => is_string($id) && strlen($id) <= 128), 0, 1000));
        }

        $presence = PresenceStore::fromConfig()->touch($model, $entry);
        $realtime->presence($model, $presence);

        return $this->success(['presence' => $presence]);
    }

    /**
     * The board named in the body, if the user may see it (or draw on it, with
     * `$edit`).
     */
    private function board(Request $request, bool $edit): Board|JsonResponse
    {
        $id = self::body($request)->board ?? null;
        if (is_string($id) && ctype_digit($id)) {
            $id = (int) $id;
        }
        if (! is_int($id) || $id < 1) {
            return $this->fail('not_found', __('Доска не найдена'), 404);
        }

        $board = Board::query()->find($id, ['id', 'title', 'owner_type', 'owner_id', 'seq', 'locked']);
        if ($board === null) {
            return $this->fail('not_found', __('Доска не найдена'), 404);
        }
        $user = self::user();
        if (! BoardAccess::canView($user, $board)) {
            return $this->fail('forbidden', __('Нет доступа к доске'), 403);
        }
        if ($edit && ! BoardAccess::canEdit($user, $board)) {
            return $this->fail('forbidden', __('Нет права изменять доску'), 403);
        }

        return $board;
    }

    private static function user(): ?object
    {
        return Auth::guard(Panels::currentGuard())->user();
    }

    /**
     * The JSON body with its objects kept as objects: the operations of a batch
     * tell `{}` from `[]`, which an array would lose.
     */
    private static function body(Request $request): stdClass
    {
        $body = json_decode((string) $request->getContent(), false);

        return $body instanceof stdClass ? $body : new stdClass;
    }

    private function fail(string $key, string $message, int $status): JsonResponse
    {
        return $this->error(['errorKey' => $key, 'message' => $message], $status);
    }
}
