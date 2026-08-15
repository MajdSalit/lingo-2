<?php

namespace App\Exceptions\Accountant;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A refusal that carries its own status code and still answers in Phase 1's
 * `{status, message}` envelope.
 *
 * The branch rules of spec §2.2 are enforced inside the services — the codebase has no
 * policy or middleware layer, and spec §8 says that is deliberate — so a service needs a
 * way to answer 403 or 409 without the controller re-deriving the rule from models it is
 * not allowed to touch.
 *
 * It extends HttpException because App\Exceptions\Handler hands anything implementing
 * HttpExceptionInterface to the framework handler, which calls render() on an exception
 * that defines one; that is how the envelope survives. Throwing HttpResponseException
 * instead would NOT work — it does not implement that interface, so this app's handler
 * would turn a deliberate 403 into a 500.
 */
class AccountantApiException extends HttpException
{
    /** The caller is not the branch this operation belongs to (spec §2.2). */
    public static function forbidden(string $message): self
    {
        return new self(403, $message);
    }

    /** The row exists and the caller owns it, but its state does not allow the operation. */
    public static function conflict(string $message): self
    {
        return new self(409, $message);
    }

    /**
     * The request itself is the problem: it asks for something that is not a legal move
     * at all, whatever the row's state. The shipment ladder (spec §4.2) pins 400 for a
     * backwards transition rather than the 409 the supply-request guards use — a
     * shipment cannot walk back down the ladder from ANY state, so there is no state the
     * caller could wait for and retry from, which is what 409 would imply.
     */
    public static function badRequest(string $message): self
    {
        return new self(400, $message);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => $this->getMessage(),
        ], $this->getStatusCode());
    }
}
