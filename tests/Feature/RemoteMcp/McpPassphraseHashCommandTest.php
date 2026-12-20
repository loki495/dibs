<?php

declare(strict_types=1);

it('prints a quoted password hash line for a confirmed passphrase', function (): void {
    $this->artisan('dibs:mcp:passphrase-hash')
        ->expectsQuestion('Passphrase (at least 12 characters)', 'correct horse battery')
        ->expectsQuestion('Confirm passphrase', 'correct horse battery')
        ->expectsOutputToContain("DIBS_MCP_PASSPHRASE_HASH='$")
        ->assertSuccessful();
});

it('refuses a short passphrase', function (): void {
    $this->artisan('dibs:mcp:passphrase-hash')
        ->expectsQuestion('Passphrase (at least 12 characters)', 'short')
        ->expectsOutput('The passphrase must be at least 12 characters.')
        ->doesntExpectOutputToContain('DIBS_MCP_PASSPHRASE_HASH')
        ->assertFailed();
});

it('refuses a confirmation that does not match', function (): void {
    $this->artisan('dibs:mcp:passphrase-hash')
        ->expectsQuestion('Passphrase (at least 12 characters)', 'correct horse battery')
        ->expectsQuestion('Confirm passphrase', 'correct horse batterx')
        ->expectsOutput('The passphrases do not match.')
        ->doesntExpectOutputToContain('DIBS_MCP_PASSPHRASE_HASH')
        ->assertFailed();
});
