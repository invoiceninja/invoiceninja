<?php

// These unqualified native calls bypass Laravel's HTTP transport. Keep the
// fixtures in the callers' namespaces so PHP's global functions stay intact.
namespace App\Jobs\Company {
    function file_get_contents(string $filename, ...$options): string|false
    {
        if (str_starts_with($filename, 'http://ip-api.com/json/')) {
            // An unknown location exercises CreateCompany's US fallback.
            return '{"status":"fail"}';
        }

        return \file_get_contents($filename, ...$options);
    }
}

namespace App\Rules {
    function gethostbyname(string $hostname): string
    {
        return match (strtolower($hostname)) {
            'example.com', 'hook.com' => '93.184.216.34',
            'localhost' => '127.0.0.1',
            // Like PHP, preserve IP literals and return the input on failure.
            default => $hostname,
        };
    }
}

namespace Egulias\EmailValidator\Validation {
    function dns_get_record(string $hostname, int $type): array
    {
        return \Tests\Support\TestDns::records($hostname, $type);
    }
}

namespace Modules\Admin\Services\Spam {
    function dns_get_record(string $hostname, int $type): array
    {
        return \Tests\Support\TestDns::records($hostname, $type);
    }
}

namespace App\Jobs\Mail {
    function dns_get_record(string $hostname, int $type): array
    {
        return \Tests\Support\TestDns::records($hostname, $type);
    }
}

namespace App\Services\Email {
    function dns_get_record(string $hostname, int $type): array
    {
        return \Tests\Support\TestDns::records($hostname, $type);
    }
}

namespace App\Http\Requests\Account {
    function dns_get_record(string $hostname, int $type): array
    {
        return \Tests\Support\TestDns::records($hostname, $type);
    }
}
