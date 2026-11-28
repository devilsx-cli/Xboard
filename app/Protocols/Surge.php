<?php

namespace App\Protocols;

use App\Utils\Helper;
use Illuminate\Support\Facades\File;
use App\Support\AbstractProtocol;
use App\Models\Server;

class Surge extends AbstractProtocol
{
    public $flags = ['surge'];
    const CUSTOM_TEMPLATE_FILE = 'resources/rules/custom.surge.conf';
    const DEFAULT_TEMPLATE_FILE = 'resources/rules/default.surge.conf';

    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_VMESS,
        Server::TYPE_VLESS,
        Server::TYPE_TROJAN,
        Server::TYPE_HYSTERIA,
        Server::TYPE_ANYTLS,
        Server::TYPE_SOCKS,
        Server::TYPE_HTTP,
    ];
    protected $protocolRequirements = [
        'surge.hysteria.protocol_settings.version' => [2 => '2398'],
    ];

    protected function isCompatible($server)
    {
        if ($server['type'] === Server::TYPE_VLESS) {
            return $this->supportsVless();
        }

        if ($server['type'] === Server::TYPE_ANYTLS && $this->platform() !== null
            && filled($this->clientVersion) && str_contains($this->clientVersion, '.')) {
            return $this->supportsRelease('5.17.0', '6.4.3');
        }

        if ($server['type'] === Server::TYPE_HYSTERIA && (int) data_get($server, 'protocol_settings.version') === 2
            && filled($this->clientVersion) && str_contains($this->clientVersion, '.')) {
            // Some Surge clients identify by release version instead of build number.
            $isMac = preg_match('/\b(mac|macos|macintosh)\b/i', $this->userAgent ?? '') === 1;
            return version_compare($this->clientVersion, $isMac ? '5.4.0' : '5.8.0', '>=');
        }

        return parent::isCompatible($server);
    }

    private function supportsVless(): bool
    {
        if ($this->clientVersion !== null && ctype_digit($this->clientVersion)) {
            // The first Mac release with VLESS is 6.12.0 (build 12860).
            return $this->platform() !== 'ios' && (int) $this->clientVersion >= 12860;
        }

        return $this->supportsRelease('6.0.0', '6.12.0');
    }

    private function supportsRelease(string $ios, string $mac): bool
    {
        if (blank($this->clientVersion) || !str_contains($this->clientVersion, '.')) {
            return false;
        }
        $version = implode('.', array_pad(explode('.', $this->clientVersion), 3, '0'));
        return match ($this->platform()) {
            'mac' => version_compare($version, $mac, '>='),
            'ios' => version_compare($version, $ios, '>='),
            default => version_compare($version, $ios, '>=') && version_compare($version, $mac, '>='),
        };
    }

    private function platform(): ?string
    {
        $agent = $this->userAgent ?? '';
        if (preg_match('/\b(mac|macos|macintosh)\b/i', $agent)) {
            return 'mac';
        }
        if (preg_match('/\b(ios|ipados|iphone|ipad|ipod)\b/i', $agent)) {
            return 'ios';
        }
        return null;
    }

    public function handle()
    {
        $servers = $this->servers;
        $user = $this->user;

        $appName = admin_setting('app_name', 'XBoard');

        $proxies = '';
        $proxyGroup = '';

        foreach ($servers as $item) {
            if (
                $item['type'] === Server::TYPE_SHADOWSOCKS
                && in_array(data_get($item, 'protocol_settings.cipher'), [
                    'aes-128-gcm',
                    'aes-192-gcm',
                    'aes-256-gcm',
                    'chacha20-ietf-poly1305',
                    '2022-blake3-aes-128-gcm',
                    '2022-blake3-aes-256-gcm'
                ])
            ) {
                $proxies .= self::buildShadowsocks($item['password'], $item);
                $proxyGroup .= $item['name'] . ', ';
            }
            if ($item['type'] === Server::TYPE_VMESS) {
                $proxies .= self::buildVmess($item['password'], $item);
                $proxyGroup .= $item['name'] . ', ';
            }
            if ($item['type'] === Server::TYPE_VLESS && $this->supportsVless()) {
                $proxy = self::buildVless($item['password'], $item);
                if ($proxy !== '') {
                    $proxies .= $proxy;
                    $proxyGroup .= $item['name'] . ', ';
                }
            }
            if ($item['type'] === Server::TYPE_TROJAN) {
                $proxies .= self::buildTrojan($item['password'], $item);
                $proxyGroup .= $item['name'] . ', ';
            }
            if ($item['type'] === Server::TYPE_HYSTERIA) {
                $proxy = self::buildHysteria($item['password'], $item);
                if ($proxy !== '') {
                    $proxies .= $proxy;
                    $proxyGroup .= $item['name'] . ', ';
                }
            }
            if ($item['type'] === Server::TYPE_ANYTLS) {
                $proxy = self::buildAnyTLS($item['password'], $item);
                if ($this->supportsRelease('5.20.0', '6.7.0')
                    && ($alpn = self::normalizeAlpn(data_get($item, 'protocol_settings.alpn')))) {
                    $proxy = rtrim($proxy, "\r\n") . ',alpn="' . implode(',', $alpn) . "\"\r\n";
                }
                $proxies .= $proxy;
                $proxyGroup .= $item['name'] . ', ';
            }
            if ($item['type'] === Server::TYPE_SOCKS) {
                $proxies .= self::buildSocks($item['password'], $item);
                $proxyGroup .= $item['name'] . ', ';
            }
            if ($item['type'] === Server::TYPE_HTTP) {
                $proxies .= self::buildHttp($item['password'], $item);
                $proxyGroup .= $item['name'] . ', ';
            }
        }


        $config = subscribe_template('surge');

        // Subscription link
        $subsDomain = request()->header('Host');
        $subsURL = Helper::getSubscribeUrl($user['token'], $subsDomain ? 'https://' . $subsDomain : null);

        $config = str_replace('$subs_link', $subsURL, $config);
        $config = str_replace('$subs_domain', $subsDomain, $config);
        $config = str_replace('$proxies', $proxies, $config);
        $config = str_replace('$proxy_group', rtrim($proxyGroup, ', '), $config);

        $upload = round($user['u'] / (1024 * 1024 * 1024), 2);
        $download = round($user['d'] / (1024 * 1024 * 1024), 2);
        $useTraffic = $upload + $download;
        $totalTraffic = round($user['transfer_enable'] / (1024 * 1024 * 1024), 2);
        $unusedTraffic = $totalTraffic - $useTraffic;
        $expireDate = $user['expired_at'] === NULL ? '长期有效' : date('Y-m-d H:i:s', $user['expired_at']);
        $subscribeInfo = "title={$appName}订阅信息, content=上传流量：{$upload}GB\\n下载流量：{$download}GB\\n剩余流量：{$unusedTraffic}GB\\n套餐流量：{$totalTraffic}GB\\n到期时间：{$expireDate}";
        $config = str_replace('$subscribe_info', $subscribeInfo, $config);

        return response($config, 200)
            ->header('content-type', 'application/octet-stream')
            ->header('content-disposition', "attachment;filename*=UTF-8''" . rawurlencode($appName) . ".conf");
    }


    public static function buildShadowsocks($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $config = [
            "{$server['name']} = ss",
            "{$server['host']}",
            "{$server['port']}",
            "encrypt-method={$protocol_settings['cipher']}",
            "password={$password}",
            'tfo=true',
            'udp-relay=true'
        ];
        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $plugin = data_get($protocol_settings, 'plugin');
            $pluginOpts = data_get($protocol_settings, 'plugin_opts', '');
            // 解析插件选项
            $parsedOpts = collect(explode(';', $pluginOpts))
                ->filter()
                ->mapWithKeys(function ($pair) {
                    if (!str_contains($pair, '=')) {
                        return [];
                    }
                    [$key, $value] = explode('=', $pair, 2);
                    return [trim($key) => trim($value)];
                })
                ->all();
            switch ($plugin) {
                case 'obfs':
                    $config[] = "obfs={$parsedOpts['obfs']}";
                    if (isset($parsedOpts['obfs-host'])) {
                        $config[] = "obfs-host={$parsedOpts['obfs-host']}";
                    }
                    if (isset($parsedOpts['path'])) {
                        $config[] = "obfs-uri={$parsedOpts['path']}";
                    }
                    break;
            }
        }
        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    public static function buildVmess($uuid, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $config = [
            "{$server['name']} = vmess",
            "{$server['host']}",
            "{$server['port']}",
            "username={$uuid}",
            "vmess-aead=true",
            'tfo=true',
            'udp-relay=true'
        ];

        if (data_get($protocol_settings, 'tls')) {
            array_push($config, 'tls=true');
            if (data_get($protocol_settings, 'tls_settings')) {
                $tlsSettings = data_get($protocol_settings, 'tls_settings');
                if (data_get($tlsSettings, 'allow_insecure'))
                    array_push($config, 'skip-cert-verify=' . ($tlsSettings['allow_insecure'] ? 'true' : 'false'));
                if (data_get($tlsSettings, 'server_name'))
                    array_push($config, "sni={$tlsSettings['server_name']}");
            }
        }
        array_push($config, ...self::webSocketOptions($protocol_settings));

        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    public static function buildVless(string $uuid, array $server): string
    {
        $settings = data_get($server, 'protocol_settings', []);
        $network = data_get($settings, 'network') ?: 'tcp';
        $tls = (int) data_get($settings, 'tls', 0);
        $flow = data_get($settings, 'flow') ?: '';
        $flow = $flow === 'none' ? '' : $flow;

        if (!in_array($network, ['tcp', 'ws', 'httpupgrade', 'grpc', 'xhttp'], true)
            || !in_array($tls, [0, 1, 2], true)
            || ($tls === 2 && in_array($network, ['ws', 'httpupgrade'], true))
            || ($tls === 0 && $network === 'grpc')
            || ($flow !== '' && ($network !== 'tcp' || $tls === 0
                || !in_array($flow, ['xtls-rprx-vision', 'xtls-rprx-vision-udp443'], true)))
            || ($network === 'tcp' && (data_get($settings, 'network_settings.header.type') ?: 'none') !== 'none')
            || data_get($settings, 'encryption.enabled')
            || data_get($settings, 'tls_settings.ech.enabled')) {
            return '';
        }

        $host = $server['host'];
        $port = filter_var($server['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (!$port || !self::validPolicyValue($host) || !self::validPolicyValue($uuid)
            || preg_match('/[\r\n]/', $server['name'])) {
            return '';
        }
        $options = ["{$server['name']} = vless", $host, $port, "username={$uuid}"];
        $params = [];
        if ($flow !== '') {
            $params['flow'] = $flow;
        }

        if ($tls === 1) {
            $options[] = 'tls=true';
            $params['sni'] = data_get($settings, 'tls_settings.server_name');
            if (data_get($settings, 'tls_settings.allow_insecure')) {
                $options[] = 'skip-cert-verify=true';
            }
        } elseif ($tls === 2) {
            $params['sni'] = data_get($settings, 'reality_settings.server_name');
            $params['reality-public-key'] = data_get($settings, 'reality_settings.public_key');
            $params['reality-short-id'] = data_get($settings, 'reality_settings.short_id') ?? '';
            $key = $params['reality-public-key'];
            $shortId = $params['reality-short-id'];
            $decoded = is_string($key) ? base64_decode(strtr($key, '-_', '+/'), true) : false;
            if (!self::validPolicyValue($params['sni']) || $decoded === false || strlen($decoded) !== 32
                || !is_string($shortId) || !preg_match('/^(?:[0-9a-fA-F]{2}){0,8}$/D', $shortId)) {
                return '';
            }
        }

        $transport = data_get($settings, 'network_settings', []);
        switch ($network) {
            case 'ws':
            case 'httpupgrade':
                $options[] = 'ws=true';
                if ($network === 'httpupgrade') {
                    $options[] = 'ws-http-upgrade=true';
                }
                $params['ws-path'] = data_get($transport, 'path');
                $wsHost = data_get($transport, 'headers.Host') ?: data_get($transport, 'host');
                if ($wsHost) {
                    if (!self::validPolicyValue($wsHost) || str_contains($wsHost, '|')) {
                        return '';
                    }
                    $params['ws-headers'] = 'Host:' . $wsHost;
                }
                break;
            case 'grpc':
                $options[] = 'grpc=true';
                $params['grpc-service-name'] = data_get($transport, 'serviceName');
                $params['grpc-authority'] = data_get($transport, 'authority');
                if (data_get($transport, 'multiMode')) {
                    $params['grpc-mode'] = 'multi';
                }
                break;
            case 'xhttp':
                $mode = data_get($transport, 'mode');
                if (data_get($transport, 'extra') || data_get($transport, 'downloadSettings')
                    || ($mode && !in_array($mode, ['auto', 'packet-up', 'stream-up', 'stream-one'], true))) {
                    return '';
                }
                $options[] = 'xhttp=true';
                $params['xhttp-path'] = data_get($transport, 'path');
                $params['xhttp-host'] = data_get($transport, 'host');
                $params['xhttp-mode'] = $mode;
                break;
        }
        foreach ($params as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (!self::validPolicyValue($value)) {
                return '';
            }
            $options[] = "{$name}={$value}";
        }
        return implode(',', $options) . "\r\n";
    }

    private static function validPolicyValue(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && !preg_match('/[,"\x00-\x1f]/', $value);
    }

    public static function buildTrojan($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $config = [
            "{$server['name']} = trojan",
            "{$server['host']}",
            "{$server['port']}",
            "password={$password}",
            data_get($protocol_settings, 'tls_settings.server_name') ? "sni=" . data_get($protocol_settings, 'tls_settings.server_name') : "",
            'tfo=true',
            'udp-relay=true'
        ];
        if (data_get($protocol_settings, 'tls_settings.allow_insecure', false)) {
            $config[] = 'skip-cert-verify=true';
        }
        array_push($config, ...self::webSocketOptions($protocol_settings));
        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    private static function webSocketOptions(array $settings): array
    {
        if (data_get($settings, 'network') !== 'ws') {
            return [];
        }

        $options = ['ws=true'];
        if ($path = data_get($settings, 'network_settings.path')) {
            $options[] = "ws-path={$path}";
        }
        if ($host = data_get($settings, 'network_settings.headers.Host')) {
            $options[] = "ws-headers=Host:{$host}";
        }
        return $options;
    }

    //参考文档: https://manual.nssurge.com/policy/proxy.html
    public static function buildAnyTLS($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $config = [
            "{$server['name']} = anytls",
            "{$server['host']}",
            "{$server['port']}",
            "password={$password}",
        ];
        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $config[] = "sni={$serverName}";
        }
        if (data_get($protocol_settings, 'tls.allow_insecure')) {
            $config[] = 'skip-cert-verify=true';
        }
        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    //参考文档: https://manual.nssurge.com/policy/proxy.html
    public static function buildHysteria($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        if ($protocol_settings['version'] != 2)
            return '';
        $config = [
            "{$server['name']} = hysteria2",
            "{$server['host']}",
            "{$server['port']}",
            "password={$password}",
            $protocol_settings['tls']['server_name'] ? "sni={$protocol_settings['tls']['server_name']}" : "",
            // 'tfo=true', 
            'udp-relay=true'
        ];
        if (data_get($protocol_settings, 'bandwidth.up')) {
            $config[] = "upload-bandwidth={$protocol_settings['bandwidth']['up']}";
        }
        if (data_get($protocol_settings, 'bandwidth.down')) {
            $config[] = "download-bandwidth={$protocol_settings['bandwidth']['down']}";
        }
        if (data_get($protocol_settings, 'tls.allow_insecure')) {
            $config[] = !!data_get($protocol_settings, 'tls.allow_insecure') ? 'skip-cert-verify=true' : 'skip-cert-verify=false';
        }
        $obfsType = data_get($protocol_settings, 'obfs.type') ?: 'salamander';
        $obfsPassword = data_get($protocol_settings, 'obfs.password');
        if (data_get($protocol_settings, 'obfs.open') && $obfsType === 'salamander' && filled($obfsPassword)) {
            $config[] = "salamander-password={$obfsPassword}";
        }
        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    //参考文档: https://manual.nssurge.com/policy/proxy.html
    public static function buildSocks($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $type = data_get($protocol_settings, 'tls') ? 'socks5-tls' : 'socks5';
        $config = [
            "{$server['name']} = {$type}",
            "{$server['host']}",
            "{$server['port']}",
            "{$password}",
            "{$password}",
        ];

        if (data_get($protocol_settings, 'tls')) {
            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $config[] = "sni={$serverName}";
            }
            if (data_get($protocol_settings, 'tls_settings.allow_insecure')) {
                $config[] = 'skip-cert-verify=true';
            }
        }
        $config[] = 'udp-relay=true';

        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    //参考文档: https://manual.nssurge.com/policy/proxy.html
    public static function buildHttp($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $type = data_get($protocol_settings, 'tls') ? 'https' : 'http';
        $config = [
            "{$server['name']} = {$type}",
            "{$server['host']}",
            "{$server['port']}",
            "{$password}",
            "{$password}",
        ];

        if (data_get($protocol_settings, 'tls')) {
            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $config[] = "sni={$serverName}";
            }
            if (data_get($protocol_settings, 'tls_settings.allow_insecure')) {
                $config[] = 'skip-cert-verify=true';
            }
        }

        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }
}
