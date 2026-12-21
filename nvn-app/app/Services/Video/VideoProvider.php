<?php

namespace App\Services\Video;

use App\Models\Session;
use App\Models\User;

/**
 * Provider-agnostic video interface. Swap the concrete implementation
 * (Agora, Zoom Video SDK, Daily, etc.) in config/video.php without touching
 * the rest of the app.
 *
 * The verification call is NOT recorded — implementations must not enable
 * recording. The defensible evidence is the VerificationRecord + audit log.
 */
interface VideoProvider
{
    /** Provision (or reuse) a room for a session and return its identifier. */
    public function ensureRoom(Session $session): string;

    /**
     * Issue the credentials a participant's browser needs to join.
     * Returns an array consumed by the front-end (shape varies by provider).
     */
    public function joinCredentials(Session $session, User $user, string $role): array;

    /**
     * Credentials for someone who came in on the session's guest link: a
     * second signatory, a witness, an interpreter. They have no account, so
     * they are named by what they typed and keyed by their session_guests
     * row. Never an owner of the call. A provider that cannot admit guests
     * returns 'unavailable' => 'guests_unsupported' and no token.
     */
    public function guestCredentials(Session $session, string $name, string $guestKey): array;

    /** A short machine name, e.g. 'agora', 'daily', 'manual'. */
    public function name(): string;
}
