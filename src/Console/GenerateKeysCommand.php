<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Console;

use Illuminate\Console\Command;
use Sealcomms\Keys\KeyGenerator;
use Sealcomms\Protocol;

/**
 * Prints new key material for .env (SPEC 4.1). Writes .env only with --write after confirmation.
 */
final class GenerateKeysCommand extends Command
{
    protected $signature = 'sealcomms:generate-keys
        {--transport : Generate SEALCOMMS_TRANSPORT_KEY}
        {--signing : Generate SEALCOMMS_SIGNING_KEY}
        {--next : Generate SEALCOMMS_SIGNING_NEXT_KEY (rotation, announce phase)}
        {--bff=* : BFF client ids to generate SEALCOMMS_BFF_SECRET_<ID> for}
        {--write : Write the values into the .env file (asks for confirmation)}
        {--force : With --write, do not ask for confirmation}';

    protected $description = 'Generate Sealcomms keys and print them for .env';

    public function handle(): int
    {
        $bff = array_values(array_filter(array_map('trim', explode(',', implode(',', (array) $this->option('bff'))))));
        foreach ($bff as $id) {
            if (preg_match(Protocol::BFF_CLIENT_ID_PATTERN, $id) !== 1) {
                $this->error('Invalid BFF client id "' . $id . '": it must match ' . trim(Protocol::BFF_CLIENT_ID_PATTERN, '/'));

                return self::FAILURE;
            }
        }
        $selected = $this->option('transport') || $this->option('signing') || $this->option('next') || $bff !== [];
        $values = [];
        $notes = [];

        if (!$selected || $this->option('transport')) {
            $t = KeyGenerator::transportKey();
            $values['SEALCOMMS_TRANSPORT_KEY'] = $t['secret'];
            $notes[] = 'transport key id: ' . $t['key_id'];
        }
        if (!$selected || $this->option('signing')) {
            $s = KeyGenerator::signingKey();
            $values['SEALCOMMS_SIGNING_KEY'] = $s['secret'];
            $notes[] = 'signing key id: ' . $s['key_id'] . ', public key (pin it in clients): ' . $s['public_key'];
        }
        if ($this->option('next')) {
            $n = KeyGenerator::signingKey('SEALCOMMS_SIGNING_NEXT_KEY');
            $values['SEALCOMMS_SIGNING_NEXT_KEY'] = $n['secret'];
            $notes[] = 'next signing key id: ' . $n['key_id'] . ', public key (pin it before promoting): ' . $n['public_key'];
        }
        if ($bff !== []) {
            $values['SEALCOMMS_BFF_CLIENTS'] = implode(',', $bff);
            foreach ($bff as $id) {
                $values[KeyGenerator::bffSecretVariable($id)] = KeyGenerator::bffSecret();
            }
            $notes[] = 'give each BFF its id as SEALCOMMS_BFF_CLIENT_ID and its secret as SEALCOMMS_BFF_SECRET';
        }

        if (!$this->option('write')) {
            foreach ($values as $name => $value) {
                $this->line($name . '=' . $value);
            }
            foreach ($notes as $note) {
                $this->line('# ' . $note);
            }
            $this->newLine();
            $this->comment('Nothing was stored. Paste these lines into .env (keep them out of version control).');

            return self::SUCCESS;
        }

        return $this->write($values, $notes);
    }

    /**
     * @param array<string, string> $values
     * @param list<string> $notes
     */
    private function write(array $values, array $notes): int
    {
        $path = $this->laravel->environmentFilePath();
        if (!is_file($path) || !is_writable($path)) {
            $this->error('The .env file was not found or is not writable: ' . $path);

            return self::FAILURE;
        }
        $content = (string) file_get_contents($path);
        $replaced = array_values(array_filter(array_keys($values), static fn (string $name): bool => self::currentValue($content, $name) !== ''));
        $question = 'Write ' . implode(', ', array_keys($values)) . ' into ' . $path . '?';
        if ($replaced !== []) {
            $this->warn('These variables already have a value and will be replaced: ' . implode(', ', $replaced) . '.');
            if (in_array('SEALCOMMS_TRANSPORT_KEY', $replaced, true)) {
                $this->warn('Replacing the transport key changes its key id: every existing session ends.');
            }
        }
        if (!$this->option('force') && !$this->confirm($question, false)) {
            $this->info('Nothing was written.');

            return self::FAILURE;
        }
        foreach ($values as $name => $value) {
            $line = $name . '=' . $value;
            $pattern = '/^' . preg_quote($name, '/') . '=.*$/m';
            $content = preg_match($pattern, $content) === 1
                ? (string) preg_replace_callback($pattern, static fn (): string => $line, $content, 1)
                : rtrim($content, "\n") . "\n" . $line . "\n";
        }
        file_put_contents($path, $content);
        foreach ($notes as $note) {
            $this->line('# ' . $note);
        }
        $this->info('Written to ' . $path . '. Run "php artisan config:clear" if the configuration is cached.');

        return self::SUCCESS;
    }

    private static function currentValue(string $content, string $name): string
    {
        if (preg_match('/^' . preg_quote($name, '/') . '=(.*)$/m', $content, $m) !== 1) {
            return '';
        }

        return trim($m[1], " \t\"'");
    }
}
