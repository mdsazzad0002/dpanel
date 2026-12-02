<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Upload-folder PHP, hotlink protection, Cloudflare-only, firewall and DDoS settings for a website. */
class WebsiteGuardSetting extends Model
{
    protected $primaryKey = 'website_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['website_id', 'no_php_paths', 'denied_paths', 'denied_extensions', 'hotlink_protection', 'hotlink_allowed_hosts', 'cloudflare_only', 'waf_mode', 'ddos_enabled', 'ddos_cloudflare_only_before'];

    protected $casts = [
        'hotlink_protection' => 'boolean',
        'cloudflare_only' => 'boolean',
        'ddos_enabled' => 'boolean',
        'ddos_cloudflare_only_before' => 'boolean',
    ];

    public const WAF_MODES = ['off', 'detect', 'block'];

    /** @return list<string> */
    public function noPhpPaths(): array
    {
        return self::split($this->no_php_paths);
    }

    /** @return list<string> */
    public function deniedPaths(): array
    {
        return self::split($this->denied_paths);
    }

    /** `tpl` site-wide or `/modules/*.yml` under a folder. @return list<string> */
    public function deniedExtensions(): array
    {
        return self::split($this->denied_extensions);
    }

    /** @return list<string> */
    public function hotlinkAllowedHosts(): array
    {
        return self::split($this->hotlink_allowed_hosts);
    }

    /** @return list<string> */
    private static function split(?string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $value))));
    }
}
