<?php
namespace App\Interfaces;
interface AuthServiceInterface{
    /**
     * Attempt to authenticate a user and return a token.
     *
     * @param array $credentials
     * @return string|null Returns the plain text token, or null on failure.
     */
    public function login(array $credentials): ?string;
}