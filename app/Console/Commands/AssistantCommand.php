<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Console\Commands;

use App\Services\Assistant\AssistantGate;
use App\Services\Assistant\AssistantTools;
use Illuminate\Console\Command;

class AssistantCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ninja:assistant
                            {action : status, on, off, beta-on, beta-off, allow, block, clear, block-version or unblock-version}
                            {--tool= : A write tool, for on, off, block-version and unblock-version}
                            {--account= : An account key, for allow, block and clear}
                            {--client-version= : A client version, for block-version and unblock-version}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Turn the AI assistant, one of its write tools, or one account on or off without a deploy';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $switches = AssistantGate::switches();
        $tool = (string) $this->option('tool');
        $account = (string) $this->option('account');
        $version = (string) $this->option('client-version');
        $action = (string) $this->argument('action');

        if ($tool !== '' && ! in_array($tool, AssistantTools::WRITE_TOOLS, true)) {
            $this->error('The tool must be one of: ' . implode(', ', AssistantTools::WRITE_TOOLS));

            return self::FAILURE;
        }

        if (in_array($action, ['allow', 'block', 'clear'], true) && $account === '') {
            $this->error('Give the account with --account=<key>.');

            return self::FAILURE;
        }

        if (in_array($action, ['block-version', 'unblock-version'], true) && ($tool === '' || $version === '')) {
            $this->error('Give the tool and the version with --tool= and --client-version=.');

            return self::FAILURE;
        }

        switch ($action) {
            case 'status':
                break;

            case 'on':
            case 'off':
                if ($tool === '') {
                    $switches['off'] = $action === 'off';
                } else {
                    $switches['tools_off'] = array_values(array_diff($switches['tools_off'], [$tool]));

                    if ($action === 'off') {
                        $switches['tools_off'][] = $tool;
                    }
                }
                break;

            case 'beta-on':
            case 'beta-off':
                $switches['beta'] = $action === 'beta-on';
                break;

            case 'allow':
            case 'block':
                $switches['accounts'][$account] = $action;
                break;

            case 'clear':
                unset($switches['accounts'][$account]);
                break;

            case 'block-version':
                $switches['blocked_versions'][$tool] = array_values(array_unique([...($switches['blocked_versions'][$tool] ?? []), $version]));
                break;

            case 'unblock-version':
                $switches['blocked_versions'][$tool] = array_values(array_diff($switches['blocked_versions'][$tool] ?? [], [$version]));
                break;

            default:
                $this->error("Unknown action {$action}.");

                return self::FAILURE;
        }

        if ($action !== 'status') {
            AssistantGate::saveSwitches($switches);
        }

        $this->line(json_encode(AssistantGate::switches(), JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
