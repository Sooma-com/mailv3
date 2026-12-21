<?php
declare(strict_types=1);

interface reset_password_directory_driver {
    public function retrieve_recovery_contacts(string $username, string $domain): array;
    /**
     * Store the recovery contacts of an account. A null value clears that contact.
     * Throws on failure.
     */
    public function save_recovery_contacts(string $username, string $domain, ?string $recovery_email, ?string $recovery_phone): void;
}