<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

/** Prints the DIBS_MCP_PASSPHRASE_HASH line for a passphrase typed at a hidden prompt. */
class McpPassphraseHashCommand extends Command
{
    private const int MIN_LENGTH = 12;

    protected $signature = 'dibs:mcp:passphrase-hash';

    protected $description = 'Hash the passphrase that approves remote MCP connector clients';

    public function handle(): int
    {
        $passphrase = (string) $this->secret('Passphrase (at least '.self::MIN_LENGTH.' characters)');
        if (mb_strlen($passphrase) < self::MIN_LENGTH) {
            $this->error('The passphrase must be at least '.self::MIN_LENGTH.' characters.');

            return self::FAILURE;
        }
        if ((string) $this->secret('Confirm passphrase') !== $passphrase) {
            $this->error('The passphrases do not match.');

            return self::FAILURE;
        }

        $this->line('Add this line to .env (the single quotes keep the $ signs literal):');
        $this->line("DIBS_MCP_PASSPHRASE_HASH='".password_hash($passphrase, PASSWORD_DEFAULT)."'");

        return self::SUCCESS;
    }
}
