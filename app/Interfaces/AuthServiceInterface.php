<?php

namespace App\Interfaces;

interface AuthServiceInterface
{
    /**
     * Attempt to authenticate a user and return a token.
     *
     * @return string|null Returns the plain text token, or null on failure.
     */
    public function login(array $credentials): ?string;

    /**
     * Revoke the user's current authentication token.
     */
    public function logout(): bool;
}
