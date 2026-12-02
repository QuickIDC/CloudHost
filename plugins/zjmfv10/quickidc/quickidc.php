<?php
/**
 * 快简云 QuickIDC - 魔方业务管理系统 V10 服务器模块
 *
 * 安装目录：/public/plugins/server/idcsmart_common/module/quickidc/
 * 入口文件：quickidc.php
 *
 * 对接 QuickIDC CloudHost Go 版 REST API，支持开通、暂停、删除、开关机、
 * 重装、改密、控制台、NAT、公网 IPv4/IPv6、反向代理等能力。
 */

use app\common\model\HostModel;
use app\common\model\HostIpModel;
use server\idcsmart_common\model\IdcsmartCommonServerHostLinkModel;

if (!defined('QUICKIDC_DEBUG')) {
    define('QUICKIDC_DEBUG', false);
}

// ============================================================================
// 基础信息
// ============================================================================

function quickidc_MetaData()
{
    return [
        'DisplayName' => '快简云 QuickIDC（魔方V10）',
        'Version'     => '1.0.0',
        'APIVersion'  => '1.0.0',
        'HelpDoc'     => 'https://github.com/QuickIDC/CloudHost',
    ];
}

function quickidc_ConfigOptions()
{
    return [
        [
            'type'        => 'text',
            'name'        => '主控主机名称',
            'description' => 'QuickIDC 中的 hs_name，必填',
            'default'     => '',
            'key'         => 'host_name',
        ],
        [
            'type'        => 'text',
            'name'        => '默认镜像',
            'description' => '如 debian12，需与主控镜像名一致',
            'default'     => 'debian12',
            'key'         => 'image',
        ],
        [
            'type'        => 'text',
            'name'        => 'CPU 核数',
            'description' => '核',
            'default'     => '1',
            'key'         => 'cpus',
        ],
        [
            'type'        => 'text',
            'name'        => '内存(MB)',
            'description' => 'MB',
            'default'     => '1024',
            'key'         => 'memory',
        ],
        [
            'type'        => 'text',
            'name'        => '硬盘(MB)',
            'description' => 'MB',
            'default'     => '8192',
            'key'         => 'disk',
        ],
        [
            'type'        => 'text',
            'name'        => 'GPU 显存(MB)',
            'description' => '0 表示不分配',
            'default'     => '0',
            'key'         => 'gpu_mem',
        ],
        [
            'type'        => 'text',
            'name'        => '入站带宽(Mbps)',
            'description' => '下行带宽，0 表示不限',
            'default'     => '100',
            'key'         => 'ingress',
        ],
        [
            'type'        => 'text',
            'name'        => '出站带宽(Mbps)',
            'description' => '上行带宽，0 表示不限',
            'default'     => '100',
            'key'         => 'egress',
        ],
        [
            'type'        => 'text',
            'name'        => '月流量(MB)',
            'description' => '0 表示不限',
            'default'     => '102400',
            'key'         => 'traffic_limit',
        ],
        [
            'type'        => 'text',
            'name'        => 'NAT 转发数',
            'description' => '允许创建的端口映射数量',
            'default'     => '10',
            'key'         => 'nat_limit',
        ],
        [
            'type'        => 'text',
            'name'        => '反向代理数',
            'description' => '允许创建的反向代理数量',
            'default'     => '10',
            'key'         => 'proxy_limit',
        ],
        [
            'type'        => 'text',
            'name'        => '公网 IPv4 数',
            'description' => '独立公网 IPv4 数量',
            'default'     => '1',
            'key'         => 'ipv4_limit',
        ],
        [
            'type'        => 'text',
            'name'        => '公网 IPv6 数',
            'description' => '独立公网 IPv6 数量',
            'default'     => '1',
            'key'         => 'ipv6_limit',
        ],
        [
            'type'        => 'text',
            'name'        => '最大备份数',
            'description' => '默认 1',
            'default'     => '1',
            'key'         => 'bak_num',
        ],
        [
            'type'        => 'text',
            'name'        => '最大光盘数',
            'description' => '默认 1',
            'default'     => '1',
            'key'         => 'iso_num',
        ],
        [
            'type'        => 'text',
            'name'        => 'PCIe 直通设备',
            'description' => '多个 ID 用英文逗号分隔',
            'default'     => '',
            'key'         => 'pci_ids',
        ],
        [
            'type'        => 'text',
            'name'        => 'USB 直通设备',
            'description' => '多个 ID 用英文逗号分隔',
            'default'     => '',
            'key'         => 'usb_ids',
        ],
        [
            'type'        => 'text',
            'name'        => '最大数据盘数',
            'description' => '默认 1',
            'default'     => '1',
            'key'         => 'dat_num',
        ],
        [
            'type'        => 'text',
            'name'        => '数据盘总容量(MB)',
            'description' => '0 表示不限',
            'default'     => '0',
            'key'         => 'dat_all',
        ],
        [
            'type'        => 'text',
            'name'        => '流量重置规则',
            'description' => '格式：天数,超限限速Mbps,上次重置时间戳；如 31,10,0',
            'default'     => '31,10,0',
            'key'         => 'flu_rst',
        ],
        [
            'type'        => 'text',
            'name'        => '主控套餐名称',
            'description' => '可选。填写后资源与配额以主控套餐为准',
            'default'     => '',
            'key'         => 'plan_name',
        ],
    ];
}

// ============================================================================
// 参数 / 选项 / URL
// ============================================================================

function quickidc_Debug($message, $data = null)
{
    if (!QUICKIDC_DEBUG) {
        return;
    }
    if (is_array($data)) {
        foreach (['accesshash', 'server_password', 'password'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = '***';
            }
        }
    }
    $log = '[QUICKIDC] ' . $message;
    if ($data !== null) {
        $log .= ' | ' . json_encode($data, JSON_UNESCAPED_UNICODE);
    }
    error_log($log);
}

function quickidc_Opt($params, $key, $default = '')
{
    if (!isset($params['configoptions'][$key])) {
        return $default;
    }
    $value = $params['configoptions'][$key];
    if (is_array($value)) {
        return $default;
    }
    $value = trim((string)$value);
    return $value === '' ? $default : $value;
}

function quickidc_PostData()
{
    $post = [];
    if (function_exists('input')) {
        try {
            $tmp = input('post.');
            if (is_array($tmp)) {
                $post = $tmp;
            }
        } catch (\Exception $e) {
            // 非 V10 环境或 CLI 测试时忽略
        }
    }
    if (empty($post)) {
        $post = $_POST;
    }
    if (empty($post)) {
        $raw = file_get_contents('php://input');
        if (is_string($raw) && $raw !== '') {
            parse_str($raw, $post);
        }
    }

    return $post;
}

function quickidc_Post($key, $default = '')
{
    $post = quickidc_PostData();
    if (!isset($post[$key]) || !is_scalar($post[$key])) {
        return $default;
    }
    return trim((string)$post[$key]);
}

function quickidc_PostArray($key)
{
    $post = quickidc_PostData();
    if (!isset($post[$key])) {
        return [];
    }
    if (is_array($post[$key])) {
        return $post[$key];
    }
    if (is_string($post[$key]) && trim($post[$key]) !== '') {
        return array_values(array_filter(array_map('trim', explode(',', $post[$key])), 'strlen'));
    }
    return [];
}

function quickidc_Secure($params)
{
    return !empty($params['secure']);
}

function quickidc_BaseUrl($params)
{
    $host = trim((string)($params['server_ip'] ?? ''));
    if ($host === '') {
        $host = trim((string)($params['server_host'] ?? ''));
    }
    if ($host === '') {
        $host = trim((string)($params['hostname'] ?? ''));
    }
    $host = preg_replace('#^https?://#i', '', $host);
    $host = rtrim($host, '/');
    if ($host === '') {
        return '';
    }

    $port = trim((string)($params['port'] ?? ''));
    $hostOnly = $host;

    if (preg_match('#^\[([^\]]+)\](?::(\d+))?$#', $host, $matches)) {
        $hostOnly = $matches[1];
        if (!empty($matches[2])) {
            $port = $matches[2];
        }
    } elseif (substr_count($host, ':') === 1) {
        list($name, $portText) = explode(':', $host, 2);
        if (ctype_digit($portText)) {
            $hostOnly = $name;
            $port = $portText;
        }
    }

    if (strpos($hostOnly, ':') !== false) {
        $hostOnly = '[' . trim($hostOnly, '[]') . ']';
    }

    $base = (quickidc_Secure($params) ? 'https' : 'http') . '://' . $hostOnly;
    if ($port !== '') {
        $base .= ':' . $port;
    }
    return $base;
}

function quickidc_Token($params)
{
    $token = trim((string)($params['accesshash'] ?? ''));
    if ($token === '') {
        $token = trim((string)($params['server_password'] ?? ''));
    }
    return $token;
}

function quickidc_HostName($params)
{
    return trim((string)quickidc_Opt($params, 'host_name', ''));
}

function quickidc_VmId($params)
{
    return (int)($params['vserverid'] ?? 0);
}

function quickidc_VmUuid($params, $forCreate = false)
{
    $id = quickidc_VmId($params);
    if ($id <= 0 && $forCreate) {
        $id = (int)($params['hostid'] ?? 0);
    }
    return $id > 0 ? 'zj-' . $id : '';
}

function quickidc_Path($value)
{
    return rawurlencode((string)$value);
}

function quickidc_NormalizeImage($value)
{
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }
    if (strpos($value, '^') !== false) {
        $parts = explode('^', $value);
        $value = trim((string)end($parts));
    }
    return $value;
}

// ============================================================================
// HTTP / CSRF
// ============================================================================

function quickidc_RawRequest($params, $method, $path, $payload = null, $contentType = 'application/json', $extraHeaders = [])
{
    $baseUrl = quickidc_BaseUrl($params);
    if (preg_match('#^https?://#i', $path)) {
        $url = $path;
    } else {
        if ($baseUrl === '') {
            return [null, 0, null, 6];
        }
        $url = $baseUrl . '/' . ltrim($path, '/');
    }

    $headers = ['Accept: application/json'];
    $token = quickidc_Token($params);
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    if ($payload !== null) {
        $headers[] = 'Content-Type: ' . $contentType;
    }
    foreach ($extraHeaders as $header) {
        $headers[] = $header;
    }

    $curl = curl_init();
    $options = [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING       => '',
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
    ];
    if (defined('CURL_SSLVERSION_TLSv1_2')) {
        $options[CURLOPT_SSLVERSION] = CURL_SSLVERSION_TLSv1_2;
    }
    if ($payload !== null) {
        $options[CURLOPT_POSTFIELDS] = $payload;
    }
    curl_setopt_array($curl, $options);

    $raw      = curl_exec($curl);
    $errno    = curl_errno($curl);
    $error    = curl_error($curl);
    $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($errno) {
        quickidc_Debug('请求失败', ['url' => $url, 'errno' => $errno, 'error' => $error]);
        return [null, 0, null, $errno];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        $decoded = null;
    }
    quickidc_Debug('请求完成', [
        'method' => strtoupper($method),
        'url'    => $url,
        'http'   => $httpCode,
        'code'   => isset($decoded['code']) ? $decoded['code'] : null,
    ]);

    return [$decoded, $httpCode, $raw, 0];
}

function quickidc_CsrfToken($params, $force = false)
{
    static $cache = [];
    $key = quickidc_BaseUrl($params) . '|' . quickidc_Token($params);
    if (!$force && !empty($cache[$key])) {
        return $cache[$key];
    }

    list($decoded) = quickidc_RawRequest($params, 'GET', '/api/csrf-token', null, 'application/json');
    if (is_array($decoded) && !empty($decoded['csrf_token'])) {
        $cache[$key] = $decoded['csrf_token'];
        return $cache[$key];
    }

    return '';
}

function quickidc_Normalize($decoded, $httpCode)
{
    if (!is_array($decoded)) {
        return ['code' => 500, 'msg' => '服务器返回了无效的响应格式'];
    }
    if (isset($decoded['error']) && !isset($decoded['msg'])) {
        $decoded['msg'] = $decoded['error'];
    }
    if (!isset($decoded['code'])) {
        $decoded['code'] = $httpCode >= 400 ? $httpCode : 200;
    }
    return $decoded;
}

function quickidc_Http($params, $method, $path, $payload = null, $contentType = 'application/json')
{
    $method = strtoupper($method);
    $needsCsrf = !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    $headers = [];

    if ($needsCsrf) {
        $csrf = quickidc_CsrfToken($params);
        if ($csrf !== '') {
            $headers[] = 'X-CSRF-Token: ' . $csrf;
        }
    }

    list($decoded, $httpCode, $raw, $errno) = quickidc_RawRequest(
        $params, $method, $path, $payload, $contentType, $headers
    );
    if ($errno) {
        return null;
    }

    if ($needsCsrf && $httpCode === 403 && is_string($raw) && stripos($raw, 'CSRF') !== false) {
        $csrf = quickidc_CsrfToken($params, true);
        if ($csrf !== '') {
            list($decoded, $httpCode) = quickidc_RawRequest(
                $params, $method, $path, $payload, $contentType, ['X-CSRF-Token: ' . $csrf]
            );
        }
    }

    return quickidc_Normalize($decoded, $httpCode);
}

function quickidc_Json($params, $method, $path, $body = null)
{
    $method = strtoupper($method);
    $payload = null;
    if ($method !== 'GET') {
        $payload = $body === null ? '{}' : json_encode($body);
    }
    return quickidc_Http($params, $method, $path, $payload, 'application/json');
}

function quickidc_ApiOk($res)
{
    return is_array($res) && isset($res['code']) && (int)$res['code'] === 200;
}

function quickidc_ApiMsg($res, $default = '操作失败')
{
    return is_array($res) && !empty($res['msg']) ? $res['msg'] : $default;
}

// ============================================================================
// QuickIDC API 读取
// ============================================================================

function quickidc_FetchDetail($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return null;
    }
    return quickidc_Json($params, 'GET', '/api/client/detail/' . quickidc_Path($hs) . '/' . quickidc_Path($vm));
}

function quickidc_PublicIPList($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return null;
    }
    return quickidc_Json($params, 'GET', '/api/hosts/' . quickidc_Path($hs) . '/vms/' . quickidc_Path($vm) . '/public_ips');
}

function quickidc_RawNATList($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return null;
    }
    $res = quickidc_Json($params, 'GET', '/api/client/natget/' . quickidc_Path($hs) . '/' . quickidc_Path($vm));
    if (quickidc_ApiOk($res) && is_array($res['data'] ?? null)) {
        return $res['data'];
    }
    return null;
}

function quickidc_RawNicAll($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return null;
    }
    $res = quickidc_Json($params, 'GET', '/api/client/ipaddr/detail/' . quickidc_Path($hs) . '/' . quickidc_Path($vm));
    if (quickidc_ApiOk($res) && is_array($res['data'] ?? null)) {
        return $res['data'];
    }
    return null;
}

function quickidc_RawProxyList($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return null;
    }
    $res = quickidc_Json($params, 'GET', '/api/client/proxys/detail/' . quickidc_Path($hs) . '/' . quickidc_Path($vm));
    if (quickidc_ApiOk($res) && is_array($res['data'] ?? null)) {
        return $res['data'];
    }
    return null;
}

function quickidc_CollectIPs($params, $detail = null)
{
    $publicV4  = [];
    $privateV4 = [];
    $publicV6  = [];
    $privateV6 = [];

    $publicRes = quickidc_PublicIPList($params);
    if (quickidc_ApiOk($publicRes) && is_array($publicRes['data'] ?? null)) {
        foreach ($publicRes['data'] as $binding) {
            $addr = trim((string)($binding['public_addr'] ?? ''));
            if ($addr !== '') {
                $publicV4[] = $addr;
            }
        }
    }

    if ($detail === null) {
        $detail = quickidc_FetchDetail($params);
    }
    if (quickidc_ApiOk($detail) && isset($detail['data']['config']['nic_all'])
        && is_array($detail['data']['config']['nic_all'])) {
        foreach ($detail['data']['config']['nic_all'] as $nic) {
            $type  = strtolower((string)($nic['nic_type'] ?? 'nat'));
            $addr4 = trim((string)($nic['ip4_addr'] ?? ''));
            $addr6 = trim((string)($nic['ip6_addr'] ?? ''));

            if ($addr4 !== '') {
                if ($type === 'pub') {
                    $publicV4[] = $addr4;
                } else {
                    $privateV4[] = $addr4;
                }
            }
            if ($addr6 !== '') {
                if ($type === 'pub') {
                    $publicV6[] = $addr6;
                } else {
                    $privateV6[] = $addr6;
                }
            }
        }
    }

    $publicV4  = array_values(array_unique($publicV4));
    $privateV4 = array_values(array_unique($privateV4));
    $publicV6  = array_values(array_unique($publicV6));
    $privateV6 = array_values(array_unique($privateV6));

    return [
        'public_v4'  => $publicV4,
        'private_v4' => $privateV4,
        'public_v6'  => $publicV6,
        'private_v6' => $privateV6,
        'ipv4'       => array_values(array_unique(array_merge($publicV4, $privateV4))),
        'ipv6'       => array_values(array_unique(array_merge($publicV6, $privateV6))),
    ];
}

function quickidc_GetContainerIPs($params, $detail = null)
{
    $ips = quickidc_CollectIPs($params, $detail);

    $dedicated = '';
    if (!empty($ips['public_v4'])) {
        $dedicated = $ips['public_v4'][0];
    } elseif (!empty($ips['public_v6'])) {
        $dedicated = $ips['public_v6'][0];
    } elseif (!empty($params['server_ip'])) {
        $dedicated = trim((string)$params['server_ip']);
    } elseif (!empty($ips['private_v4'])) {
        $dedicated = $ips['private_v4'][0];
    } elseif (!empty($ips['private_v6'])) {
        $dedicated = $ips['private_v6'][0];
    }

    $assigned = [];
    foreach (array_merge($ips['public_v4'], $ips['public_v6']) as $addr) {
        if ($addr !== $dedicated) {
            $assigned[] = $addr;
        }
    }

    return [
        'dedicatedip' => $dedicated,
        'assignedips' => implode(',', array_values(array_unique($assigned))),
        'ipv4'        => $ips['ipv4'],
        'ipv6'        => $ips['ipv6'],
    ];
}

function quickidc_PrimaryIPv4($params, $detail = null)
{
    if ($detail === null) {
        $detail = quickidc_FetchDetail($params);
    }
    if (!quickidc_ApiOk($detail) || !is_array($detail['data']['config']['nic_all'] ?? null)) {
        return '';
    }
    foreach ($detail['data']['config']['nic_all'] as $nic) {
        $addr = trim((string)($nic['ip4_addr'] ?? ''));
        if ($addr !== '') {
            return $addr;
        }
    }
    return '';
}

// ============================================================================
// 数据映射
// ============================================================================

function quickidc_FormatMB($mb)
{
    $mb = (float)$mb;
    if ($mb >= 1024 * 1024) {
        return round($mb / 1024 / 1024, 2) . ' TB';
    }
    if ($mb >= 1024) {
        return round($mb / 1024, 2) . ' GB';
    }
    return round($mb, 0) . ' MB';
}

function quickidc_Percent($used, $total)
{
    $total = (float)$total;
    if ($total <= 0) {
        return 0;
    }
    return round(((float)$used / $total) * 100, 1);
}

function quickidc_PowerLabel($status)
{
    switch (strtoupper((string)$status)) {
        case 'STARTED':
        case 'RUNNING':
            return ['status' => 'on', 'text' => '运行中'];
        case 'STOPPED':
        case 'SHUTDOWN':
            return ['status' => 'off', 'text' => '已关机'];
        case 'SUSPEND':
        case 'SUSPENDED':
        case 'PAUSED':
            return ['status' => 'suspend', 'text' => '已暂停'];
        case 'ON_STOP':
            return ['status' => 'process', 'text' => '关机中'];
        case 'ON_SAVE':
            return ['status' => 'process', 'text' => '暂停中'];
        case 'ON_WAKE':
            return ['status' => 'process', 'text' => '唤醒中'];
        default:
            return ['status' => 'unknown', 'text' => '未知'];
    }
}

function quickidc_MapNATList($raw)
{
    if (!is_array($raw)) {
        return [];
    }

    $rules = [];
    foreach ($raw as $index => $rule) {
        $wan = (int)($rule['wan_port'] ?? 0);
        $lan = (int)($rule['lan_port'] ?? 0);
        if ($wan <= 0 || $lan <= 0) {
            continue;
        }
        $rules[] = [
            'wan'   => $wan,
            'lan'   => $lan,
            'tips'  => (string)($rule['nat_tips'] ?? ''),
            'index' => $index,
        ];
    }

    usort($rules, function ($a, $b) {
        if ($a['wan'] === $b['wan']) {
            return $a['lan'] - $b['lan'];
        }
        return $a['wan'] - $b['wan'];
    });

    $groups = [];
    $current = null;
    foreach ($rules as $rule) {
        if ($current !== null
            && $rule['wan'] === $current['wan_end'] + 1
            && $rule['lan'] === $current['lan_end'] + 1
            && $rule['tips'] === $current['tips']) {
            $current['wan_end'] = $rule['wan'];
            $current['lan_end'] = $rule['lan'];
            $current['indexes'][] = $rule['index'];
            continue;
        }
        if ($current !== null) {
            $groups[] = $current;
        }
        $current = [
            'wan_start' => $rule['wan'],
            'wan_end'   => $rule['wan'],
            'lan_start' => $rule['lan'],
            'lan_end'   => $rule['lan'],
            'tips'      => $rule['tips'],
            'indexes'   => [$rule['index']],
        ];
    }
    if ($current !== null) {
        $groups[] = $current;
    }

    $list = [];
    foreach ($groups as $group) {
        $isRange = $group['wan_end'] > $group['wan_start'];
        $list[] = [
            'external_port'     => $group['wan_start'],
            'internal_port'     => $group['lan_start'],
            'external_port_end' => $isRange ? $group['wan_end'] : 0,
            'internal_port_end' => $isRange ? $group['lan_end'] : 0,
            'protocol'          => 'TCP/UDP',
            'description'       => $group['tips'],
            'indexes'           => $group['indexes'],
            'indexes_csv'       => implode(',', $group['indexes']),
        ];
    }

    return $list;
}

function quickidc_MapIPv4List($raw)
{
    if (!is_array($raw)) {
        return [];
    }

    $list = [];
    foreach ($raw as $item) {
        $addr = trim((string)($item['public_addr'] ?? ''));
        if ($addr === '') {
            continue;
        }
        $list[] = [
            'public_ipv4' => $addr,
            'lan_addr'    => (string)($item['lan_addr'] ?? ''),
            'description' => (string)($item['comment'] ?? ''),
            'created_at'  => (string)($item['created_at'] ?? ''),
        ];
    }
    return $list;
}

function quickidc_MapIPv6List($raw)
{
    if (!is_array($raw)) {
        return [];
    }

    $list = [];
    foreach ($raw as $nicName => $nic) {
        if (!is_array($nic)) {
            continue;
        }
        $addr = trim((string)($nic['ip6_addr'] ?? ''));
        if ($addr === '' || strtolower((string)($nic['nic_type'] ?? 'nat')) !== 'pub') {
            continue;
        }
        $list[] = [
            'public_ipv6' => $addr,
            'nic_name'    => (string)$nicName,
            'description' => (string)($nic['nic_tips'] ?? ''),
        ];
    }
    return $list;
}

function quickidc_MapProxyList($raw)
{
    if (!is_array($raw)) {
        return [];
    }

    $list = [];
    foreach ($raw as $index => $item) {
        if (!is_array($item)) {
            continue;
        }
        $domain = (string)($item['domain'] ?? $item['web_addr'] ?? '');
        $ip     = (string)($item['backend_ip'] ?? $item['lan_addr'] ?? '');
        $port   = (int)($item['backend_port'] ?? $item['lan_port'] ?? 80);
        $list[] = [
            'domain'         => $domain,
            'backend_ip'     => $ip,
            'backend_port'   => $port,
            'target'         => $ip . ':' . $port,
            'ssl_enabled'    => !empty($item['ssl_enabled']) || !empty($item['is_https']),
            'description'    => (string)($item['description'] ?? $item['web_tips'] ?? ''),
            'proxy_index'    => (int)($item['proxy_index'] ?? $index),
        ];
    }
    return $list;
}

// ============================================================================
// 面板数据同步
// ============================================================================

function quickidc_EncryptPassword($password)
{
    if (function_exists('password_encrypt')) {
        return password_encrypt($password);
    }
    return $password;
}

function quickidc_UpdateHost($params, $detail = null, $password = null, $setActive = false)
{
    $hostid = (int)($params['hostid'] ?? 0);
    if ($hostid <= 0) {
        return;
    }

    $ips = quickidc_GetContainerIPs($params, $detail);

    $os = '';
    if (is_array($detail) && isset($detail['data']['config']['os_name'])) {
        $os = trim((string)$detail['data']['config']['os_name']);
    }
    if ($os === '') {
        $os = trim((string)quickidc_Opt($params, 'image', ''));
    }
    $os = quickidc_NormalizeImage($os);
    $username = stripos($os, 'windows') !== false ? 'administrator' : 'root';
    $traffic  = (int)quickidc_Opt($params, 'traffic_limit', 0);

    $update = [
        'dedicatedip' => $ips['dedicatedip'],
        'assignedips' => $ips['assignedips'],
        'username'    => $username,
        'vserverid'   => $hostid,
        'os'          => $os,
        'bwlimit'     => $traffic,
    ];
    if ($password !== null && $password !== '' && $password !== '******') {
        $update['password'] = quickidc_EncryptPassword($password);
    }

    try {
        $link = new IdcsmartCommonServerHostLinkModel();
        $link->where('host_id', $hostid)->update($update);
    } catch (\Exception $e) {
        quickidc_Debug('更新主机链接失败', ['error' => $e->getMessage()]);
    }

    try {
        $hostIp = new HostIpModel();
        $hostIp->hostIpSave([
            'host_id'     => $hostid,
            'dedicate_ip' => $ips['dedicatedip'],
            'assign_ip'   => $ips['assignedips'],
            'write_log'   => true,
        ]);
    } catch (\Exception $e) {
        quickidc_Debug('保存主机IP失败', ['error' => $e->getMessage()]);
    }

    if ($setActive) {
        try {
            $host = new HostModel();
            $host->where('id', $hostid)->update(['status' => 'Active']);
        } catch (\Exception $e) {
            quickidc_Debug('更新主机状态失败', ['error' => $e->getMessage()]);
        }
    }
}

function quickidc_HostLinkField($params, $field, $default = '')
{
    $hostid = (int)($params['hostid'] ?? 0);
    if ($hostid <= 0) {
        return $default;
    }
    try {
        $link = new IdcsmartCommonServerHostLinkModel();
        $row  = $link->where('host_id', $hostid)->find();
        if ($row && isset($row[$field]) && $row[$field] !== null && $row[$field] !== '') {
            return $row[$field];
        }
    } catch (\Exception $e) {
        quickidc_Debug('读取主机链接失败', ['error' => $e->getMessage()]);
    }
    return $default;
}

// ============================================================================
// 生命周期
// ============================================================================

function quickidc_TestLink($params)
{
    $token = quickidc_Token($params);
    if ($token === '') {
        return ['status' => 200, 'data' => ['server_status' => 0, 'msg' => '未配置 API Token（服务器哈希值）']];
    }

    $res = quickidc_Json($params, 'GET', '/api/system/stats');
    if (quickidc_ApiOk($res)) {
        return ['status' => 200, 'data' => ['server_status' => 1, 'msg' => '连接成功']];
    }

    return [
        'status' => 200,
        'data'   => [
            'server_status' => 0,
            'msg'           => quickidc_ApiMsg($res, '连接失败'),
        ],
    ];
}

function quickidc_GeneratePassword($length = 16)
{
    if (function_exists('rand_str')) {
        try {
            $value = rand_str($length);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        } catch (\Exception $e) {
            // 回落到本地生成
        }
    }

    $chars = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#%^&*';
    $max   = strlen($chars) - 1;
    $value = '';
    for ($i = 0; $i < $length; $i++) {
        try {
            $index = random_int(0, $max);
        } catch (\Exception $e) {
            $index = mt_rand(0, $max);
        }
        $value .= $chars[$index];
    }
    return $value;
}

function quickidc_WaitTask($params, $taskId, $timeout = 10)
{
    if ($taskId === '') {
        return null;
    }

    $deadline = time() + $timeout;
    while (time() < $deadline) {
        $res = quickidc_Json($params, 'GET', '/api/tasks/' . quickidc_Path($taskId));
        if (quickidc_ApiOk($res) && is_array($res['data'] ?? null)) {
            $task   = $res['data'];
            $status = (string)($task['status'] ?? '');
            if ($status === 'completed') {
                return ['status' => 'completed', 'msg' => (string)($task['message'] ?? '')];
            }
            if (in_array($status, ['failed', 'stopped', 'cancelled'], true)) {
                return [
                    'status' => $status,
                    'msg'    => (string)($task['error_message'] ?? $task['error'] ?? $task['message'] ?? '任务执行失败'),
                ];
            }
        }
        usleep(1500000);
    }

    return ['status' => 'timeout', 'msg' => '任务仍在执行'];
}

function quickidc_WaitDetail($params, $timeout = 6)
{
    $deadline = time() + $timeout;
    $last = null;
    while (time() < $deadline) {
        $last = quickidc_FetchDetail($params);
        if (quickidc_ApiOk($last)) {
            return $last;
        }
        usleep(1200000);
    }
    return $last;
}

function quickidc_CreateAccount($params)
{
    $hostid = (int)($params['hostid'] ?? 0);
    if ($hostid <= 0) {
        return ['status' => 'error', 'msg' => '主机ID无效'];
    }
    if (quickidc_VmId($params) > 0) {
        return '已开通,不能重复开通';
    }

    $hs = quickidc_HostName($params);
    if ($hs === '') {
        return ['status' => 'error', 'msg' => '未配置主控主机名称(host_name)'];
    }

    $vm = quickidc_VmUuid($params, true);
    if ($vm === '') {
        return ['status' => 'error', 'msg' => '无法生成虚拟机标识'];
    }
    // 本次请求内先写入本地参数，后续详情/IP 查询才能按 zj-{hostid} 访问
    $params['vserverid'] = $hostid;

    $password = trim((string)($params['password'] ?? ''));
    if ($password === '' || $password === '******') {
        $password = quickidc_GeneratePassword(16);
    }

    $vcPort = mt_rand(10000, 59999);
    $fluRstParts = array_map('intval', explode(',', (string)quickidc_Opt($params, 'flu_rst', '31,10,0')));
    $fluRst = [
        $fluRstParts[0] ?? 31,
        $fluRstParts[1] ?? 10,
        !empty($fluRstParts[2]) && $fluRstParts[2] > 0 ? $fluRstParts[2] : time(),
    ];

    $config = [
        'vm_uuid'   => $vm,
        'vm_name'   => $vm,
        'os_name'   => quickidc_NormalizeImage(quickidc_Opt($params, 'image', 'debian12')),
        'os_pass'   => $password,
        'vc_port'   => $vcPort,
        'vc_pass'   => $password,
        'cpu_num'   => (int)quickidc_Opt($params, 'cpus', 1),
        'gpu_num'   => (int)quickidc_Opt($params, 'gpu_mem', 0),
        'mem_num'   => (int)quickidc_Opt($params, 'memory', 1024),
        'hdd_num'   => (int)quickidc_Opt($params, 'disk', 8192),
        'speed_u'   => (int)quickidc_Opt($params, 'egress', 100),
        'speed_d'   => (int)quickidc_Opt($params, 'ingress', 100),
        'flu_num'   => (int)quickidc_Opt($params, 'traffic_limit', 102400),
        'flu_rst'   => $fluRst,
        'nat_num'   => (int)quickidc_Opt($params, 'nat_limit', 10),
        'web_num'   => (int)quickidc_Opt($params, 'proxy_limit', 10),
        'bak_num'   => (int)quickidc_Opt($params, 'bak_num', 1),
        'iso_num'   => (int)quickidc_Opt($params, 'iso_num', 1),
        'pci_num'   => count(array_filter(array_map('trim', explode(',', (string)quickidc_Opt($params, 'pci_ids', ''))))),
        'usb_num'   => count(array_filter(array_map('trim', explode(',', (string)quickidc_Opt($params, 'usb_ids', ''))))),
        'dat_num'   => (int)quickidc_Opt($params, 'dat_num', 1),
        'dat_all'   => (int)quickidc_Opt($params, 'dat_all', 0),
        'nic_all'   => [
            'eth0' => [
                'nic_type' => 'nat',
                'mac_addr' => quickidc_GenerateMac(),
                'ip4_addr' => '',
                'ip6_addr' => '',
            ],
        ],
    ];

    $planName = trim((string)quickidc_Opt($params, 'plan_name', ''));
    if ($planName !== '') {
        $config['plan_name'] = $planName;
    }

    $res = quickidc_Json($params, 'POST', '/api/client/create/' . quickidc_Path($hs), $config);
    if (!is_array($res)) {
        return ['status' => 'error', 'msg' => '无法连接 QuickIDC 主控'];
    }

    $code = (int)($res['code'] ?? 0);
    if ($code !== 200 && $code !== 409) {
        return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, '创建失败')];
    }

    $alreadyExists = ($code === 409);
    if (!$alreadyExists) {
        $taskId = (string)($res['data']['task_id'] ?? '');
        if ($taskId !== '') {
            $taskResult = quickidc_WaitTask($params, $taskId, 10);
            if ($taskResult !== null && !in_array($taskResult['status'], ['completed', 'timeout'], true)) {
                return ['status' => 'error', 'msg' => '创建失败: ' . $taskResult['msg']];
            }
        }
    }

    $detail = quickidc_WaitDetail($params, 6);

    $passwordKnown = !$alreadyExists;
    if (is_array($detail) && isset($detail['data']['config']['os_pass'])) {
        $existingPass = trim((string)$detail['data']['config']['os_pass']);
        if ($existingPass !== '' && $existingPass !== '******') {
            $password = $existingPass;
            $passwordKnown = true;
        }
    }

    quickidc_UpdateHost($params, $detail, $passwordKnown ? $password : null, true);

    return 'ok';
}

function quickidc_Sync($params)
{
    $vm = quickidc_VmUuid($params);
    if ($vm === '') {
        return '尚未开通';
    }

    $detail = quickidc_FetchDetail($params);
    if (!quickidc_ApiOk($detail)) {
        return ['status' => 'error', 'msg' => quickidc_ApiMsg($detail, '同步失败')];
    }

    $password = null;
    if (isset($detail['data']['config']['os_pass'])) {
        $value = trim((string)$detail['data']['config']['os_pass']);
        if ($value !== '' && $value !== '******') {
            $password = $value;
        }
    }

    quickidc_UpdateHost($params, $detail, $password, false);
    return ['status' => 'success', 'msg' => '同步成功'];
}

function quickidc_TerminateAccount($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return '尚未开通';
    }

    $confirmOwner = '';
    $detail = quickidc_FetchDetail($params);
    if (quickidc_ApiOk($detail)) {
        $ownAll = $detail['data']['config']['own_all'] ?? [];
        if (is_array($ownAll)) {
            $virtual = $hs . '-' . $vm;
            $names = [];
            foreach (array_keys($ownAll) as $name) {
                $name = (string)$name;
                if ($name === '' || $name === 'admin' || $name === $virtual) {
                    continue;
                }
                $names[] = $name;
            }
            sort($names);
            $confirmOwner = $names[0] ?? '';
        }
    }

    $path = '/api/client/delete/' . quickidc_Path($hs) . '/' . quickidc_Path($vm);
    if ($confirmOwner !== '') {
        $path .= '?confirm_owner=' . urlencode($confirmOwner);
    }

    $res = quickidc_Json($params, 'DELETE', $path);
    if (quickidc_ApiOk($res)) {
        return ['status' => 'success', 'msg' => quickidc_ApiMsg($res, '删除成功')];
    }
    return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, '删除失败')];
}

function quickidc_Power($params, $action, $okMessage, $failMessage)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return '尚未开通';
    }

    $res = quickidc_Json($params, 'POST', '/api/client/powers/' . quickidc_Path($hs) . '/' . quickidc_Path($vm), [
        'action' => $action,
    ]);
    if (quickidc_ApiOk($res)) {
        return ['status' => 'success', 'msg' => quickidc_ApiMsg($res, $okMessage)];
    }
    return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, $failMessage)];
}

function quickidc_On($params)
{
    return quickidc_Power($params, 'S_START', '开机成功', '开机失败');
}

function quickidc_Off($params)
{
    return quickidc_Power($params, 'S_CLOSE', '关机成功', '关机失败');
}

function quickidc_HardOff($params)
{
    return quickidc_Power($params, 'H_CLOSE', '强制关机成功', '强制关机失败');
}

function quickidc_Reboot($params)
{
    return quickidc_Power($params, 'S_RESET', '重启成功', '重启失败');
}

function quickidc_HardReboot($params)
{
    return quickidc_Power($params, 'H_RESET', '强制重启成功', '强制重启失败');
}

function quickidc_SuspendAccount($params)
{
    return quickidc_Power($params, 'H_CLOSE', '暂停成功', '暂停失败');
}

function quickidc_UnsuspendAccount($params)
{
    return quickidc_Power($params, 'S_START', '解除暂停成功', '解除暂停失败');
}

function quickidc_Status($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return '尚未开通';
    }

    $res = quickidc_Json($params, 'GET', '/api/client/status/' . quickidc_Path($hs) . '/' . quickidc_Path($vm));
    if (!quickidc_ApiOk($res)) {
        return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, '获取状态失败')];
    }

    $power = (string)($res['data']['power_status'] ?? '');
    if ($power === '' && isset($res['data'][0]['vm_status'])) {
        $power = (string)$res['data'][0]['vm_status'];
    }
    $label = quickidc_PowerLabel($power);

    return [
        'status' => 'success',
        'data'   => [
            'status' => $label['status'],
            'des'    => $label['text'],
        ],
    ];
}

function quickidc_Vnc($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return '尚未开通';
    }

    $statusRes = quickidc_Json($params, 'GET', '/api/client/status/' . quickidc_Path($hs) . '/' . quickidc_Path($vm));
    if (!quickidc_ApiOk($statusRes)) {
        return ['status' => 'error', 'msg' => quickidc_ApiMsg($statusRes, '无法获取虚拟机状态')];
    }
    $power = strtoupper((string)($statusRes['data']['power_status'] ?? ''));
    if (!in_array($power, ['RUNNING', 'STARTED', 'ON_WAKE'], true)) {
        return ['status' => 'error', 'msg' => '虚拟机未运行，无法连接控制台'];
    }

    $res = quickidc_Json($params, 'GET', '/api/client/remote/' . quickidc_Path($hs) . '/' . quickidc_Path($vm));
    if (!quickidc_ApiOk($res)) {
        return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, '获取控制台失败')];
    }

    $data = is_array($res['data'] ?? null) ? $res['data'] : [];
    $url  = (string)($data['console_url'] ?? $data['url'] ?? $data['novnc_url'] ?? '');
    if ($url === '') {
        $reason = (string)($data['console_error'] ?? '');
        return ['status' => 'error', 'msg' => $reason !== '' ? $reason : '控制台地址为空'];
    }
    if (!preg_match('#^https?://#i', $url)) {
        $base = quickidc_BaseUrl($params);
        if ($base !== '') {
            $url = $base . '/' . ltrim($url, '/');
        }
    }

    return ['status' => 'success', 'url' => $url, 'msg' => '控制台连接已准备就绪'];
}

function quickidc_Reinstall($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return '尚未开通';
    }

    $osRaw = trim((string)($params['reinstall_os'] ?? ''));
    if ($osRaw === '') {
        $osRaw = trim((string)($params['reinstall_os_name'] ?? ''));
    }
    $os = quickidc_NormalizeImage($osRaw);
    $password = trim((string)($params['password'] ?? ''));
    if ($os === '' && $password === '') {
        return '操作系统参数错误';
    }

    $detail = quickidc_FetchDetail($params);
    $currentOs = '';
    if (quickidc_ApiOk($detail)) {
        $currentOs = trim((string)($detail['data']['config']['os_name'] ?? ''));
    }

    if ($os !== '' && ($currentOs === '' || $os !== $currentOs)) {
        $updateRes = quickidc_Json($params, 'PUT', '/api/client/update/' . quickidc_Path($hs) . '/' . quickidc_Path($vm), [
            'os_name' => $os,
        ]);
        if (!quickidc_ApiOk($updateRes)) {
            return ['status' => 'error', 'msg' => quickidc_ApiMsg($updateRes, '更新操作系统失败')];
        }
        $taskId = (string)($updateRes['data']['task_id'] ?? '');
        if ($taskId !== '') {
            $taskResult = quickidc_WaitTask($params, $taskId, 30);
            if ($taskResult !== null && $taskResult['status'] === 'timeout') {
                return ['status' => 'error', 'msg' => '操作系统更新任务仍在执行，请稍后重试'];
            }
            if ($taskResult !== null && $taskResult['status'] !== 'completed') {
                return ['status' => 'error', 'msg' => '更新操作系统失败: ' . $taskResult['msg']];
            }
        }
    }

    $res = quickidc_Json($params, 'POST', '/api/client/reinstall/' . quickidc_Path($hs) . '/' . quickidc_Path($vm));
    if (!quickidc_ApiOk($res)) {
        return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, '重装失败')];
    }

    $taskId = (string)($res['data']['task_id'] ?? '');
    if ($taskId !== '') {
        $taskResult = quickidc_WaitTask($params, $taskId, 10);
        if ($taskResult !== null && !in_array($taskResult['status'], ['completed', 'timeout'], true)) {
            return ['status' => 'error', 'msg' => '重装失败: ' . $taskResult['msg']];
        }
    }

    if ($os !== '') {
        $osDisplay = trim((string)($params['reinstall_os_name'] ?? ''));
        if ($osDisplay === '') {
            $osDisplay = $osRaw;
        }
        try {
            $link = new IdcsmartCommonServerHostLinkModel();
            $link->where('host_id', (int)($params['hostid'] ?? 0))->update([
                'username' => stripos($osDisplay . ' ' . $os, 'windows') !== false ? 'administrator' : 'root',
                'os'       => $osDisplay,
            ]);
        } catch (\Exception $e) {
            quickidc_Debug('更新重装信息失败', ['error' => $e->getMessage()]);
        }
    }

    return ['status' => 'success', 'msg' => quickidc_ApiMsg($res, '重装任务已提交')];
}

function quickidc_CrackPassword($params, $new_pass)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return '尚未开通';
    }
    $new_pass = trim((string)$new_pass);
    if ($new_pass === '') {
        return '新密码不能为空';
    }

    $res = quickidc_Json($params, 'POST', '/api/client/password/' . quickidc_Path($hs) . '/' . quickidc_Path($vm), [
        'type'     => 'os_password',
        'password' => $new_pass,
    ]);
    if (!quickidc_ApiOk($res)) {
        return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, '密码重置失败')];
    }

    try {
        $link = new IdcsmartCommonServerHostLinkModel();
        $link->where('host_id', (int)($params['hostid'] ?? 0))->update([
            'password' => quickidc_EncryptPassword($new_pass),
        ]);
    } catch (\Exception $e) {
        quickidc_Debug('保存新密码失败', ['error' => $e->getMessage()]);
    }

    return ['status' => 'success', 'msg' => quickidc_ApiMsg($res, '密码重置成功')];
}

function quickidc_ChangePackage($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return '尚未开通';
    }

    $res = quickidc_Json($params, 'PUT', '/api/client/update/' . quickidc_Path($hs) . '/' . quickidc_Path($vm), [
        'cpu_num' => (int)quickidc_Opt($params, 'cpus', 1),
        'mem_num' => (int)quickidc_Opt($params, 'memory', 1024),
        'hdd_num' => (int)quickidc_Opt($params, 'disk', 8192),
        'speed_u' => (int)quickidc_Opt($params, 'egress', 100),
        'speed_d' => (int)quickidc_Opt($params, 'ingress', 100),
        'flu_num' => (int)quickidc_Opt($params, 'traffic_limit', 102400),
    ]);

    if (!quickidc_ApiOk($res)) {
        return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, '修改配置失败')];
    }

    $taskId = (string)($res['data']['task_id'] ?? '');
    if ($taskId !== '') {
        $taskResult = quickidc_WaitTask($params, $taskId, 10);
        if ($taskResult !== null && !in_array($taskResult['status'], ['completed', 'timeout'], true)) {
            return ['status' => 'error', 'msg' => '修改配置失败: ' . $taskResult['msg']];
        }
    }

    quickidc_Sync($params);
    return ['status' => 'success', 'msg' => quickidc_ApiMsg($res, '修改配置成功')];
}

function quickidc_Renew($params)
{
    quickidc_Sync($params);
    return ['status' => 'success', 'msg' => '续费成功'];
}

function quickidc_AdminButtonHide($params)
{
    if (quickidc_VmId($params) > 0) {
        return ['CreateAccount'];
    }
    return [
        'SuspendAccount', 'UnsuspendAccount', 'TerminateAccount',
        'On', 'Off', 'HardOff', 'Reboot', 'HardReboot',
        'Reinstall', 'CrackPassword', 'Vnc', 'Sync',
    ];
}

// ============================================================================
// 客户端自定义操作
// ============================================================================

function quickidc_GenerateMac()
{
    $mac = [];
    for ($i = 0; $i < 6; $i++) {
        $mac[] = sprintf('%02x', mt_rand(0, 255));
    }
    return implode(':', $mac);
}

function quickidc_natAdd($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return ['status' => 'error', 'msg' => '实例尚未开通'];
    }

    $lanStart = (int)quickidc_Post('sport');
    $lanEnd   = (int)quickidc_Post('sport_end');
    $wanStart = (int)quickidc_Post('dport');
    $wanEnd   = (int)quickidc_Post('dport_end');
    $countInput = (int)quickidc_Post('port_count', 1);
    $description = quickidc_Post('description');

    if ($lanEnd < $lanStart) {
        $lanEnd = $lanStart;
    }
    if ($countInput > 1 && $lanEnd === $lanStart) {
        $lanEnd = $lanStart + $countInput - 1;
    }
    if ($wanStart > 0 && $wanEnd < $wanStart) {
        $wanEnd = $wanStart;
    }

    if ($lanStart <= 0 || $lanStart > 65535 || $lanEnd > 65535) {
        return ['status' => 'error', 'msg' => '内网端口范围无效'];
    }
    if ($wanStart > 0 && ($wanStart < 10000 || $wanEnd > 65535)) {
        return ['status' => 'error', 'msg' => '外网端口范围为 10000-65535'];
    }

    $count = $lanEnd - $lanStart + 1;
    if ($wanStart > 0) {
        $wanCount = $wanEnd - $wanStart + 1;
        if ($wanCount !== $count) {
            return ['status' => 'error', 'msg' => '外网端口数量与内网端口数量不一致'];
        }
        $count = max($count, $wanCount);
    }
    if ($count < 1 || $count > 50) {
        return ['status' => 'error', 'msg' => '单次最多添加 50 个端口'];
    }

    $limit = (int)quickidc_Opt($params, 'nat_limit', 10);
    $current = quickidc_RawNATList($params);
    $currentCount = $current === null ? 0 : count($current);
    if ($currentCount + $count > $limit) {
        return ['status' => 'error', 'msg' => 'NAT 转发配额不足（剩余 ' . max(0, $limit - $currentCount) . ' 条）'];
    }

    $added = 0;
    for ($i = 0; $i < $count; $i++) {
        $res = quickidc_Json($params, 'POST', '/api/client/natadd/' . quickidc_Path($hs) . '/' . quickidc_Path($vm), [
            'lan_port' => $lanStart + $i,
            'wan_port' => $wanStart > 0 ? $wanStart + $i : 0,
            'lan_addr' => '',
            'nat_tips' => $description,
        ]);
        if (!quickidc_ApiOk($res)) {
            $msg = quickidc_ApiMsg($res, 'NAT 转发添加失败');
            if ($added > 0) {
                $msg .= '（已成功添加 ' . $added . ' 条）';
            }
            return ['status' => 'error', 'msg' => $msg];
        }
        $added++;
    }

    return ['status' => 'success', 'msg' => 'NAT 转发添加成功（' . $added . ' 条）'];
}

function quickidc_natDel($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return ['status' => 'error', 'msg' => '实例尚未开通'];
    }

    $indexes = quickidc_PostArray('indexes');
    if (empty($indexes)) {
        $single = quickidc_Post('rule_index');
        if ($single !== '') {
            $indexes = [(int)$single];
        }
    }

    if (empty($indexes)) {
        $raw = quickidc_RawNATList($params);
        if ($raw === null) {
            return ['status' => 'error', 'msg' => '获取 NAT 规则失败'];
        }
        $wanStart = (int)quickidc_Post('dport');
        $wanEnd   = (int)quickidc_Post('dport_end');
        $lanStart = (int)quickidc_Post('sport');
        $lanEnd   = (int)quickidc_Post('sport_end');
        if ($wanEnd < $wanStart) $wanEnd = $wanStart;
        if ($lanEnd < $lanStart) $lanEnd = $lanStart;

        foreach ($raw as $index => $rule) {
            $wan = (int)($rule['wan_port'] ?? 0);
            $lan = (int)($rule['lan_port'] ?? 0);
            if (($wanStart <= 0 || ($wan >= $wanStart && $wan <= $wanEnd))
                && ($lanStart <= 0 || ($lan >= $lanStart && $lan <= $lanEnd))) {
                $indexes[] = $index;
            }
        }
    }

    $indexes = array_values(array_unique(array_map('intval', $indexes)));
    if (empty($indexes)) {
        return ['status' => 'error', 'msg' => '未找到匹配的 NAT 规则'];
    }
    rsort($indexes);

    $deleted = 0;
    $lastError = '';
    foreach ($indexes as $index) {
        $res = quickidc_Json($params, 'DELETE', '/api/client/natdel/' . quickidc_Path($hs) . '/' . quickidc_Path($vm) . '/' . $index);
        if (quickidc_ApiOk($res)) {
            $deleted++;
        } else {
            $lastError = quickidc_ApiMsg($res, 'NAT 转发删除失败');
        }
    }

    if ($deleted === 0) {
        return ['status' => 'error', 'msg' => $lastError !== '' ? $lastError : 'NAT 转发删除失败'];
    }
    return [
        'status' => 'success',
        'msg'    => $lastError === '' ? 'NAT 转发删除成功（' . $deleted . ' 条）' : '已删除 ' . $deleted . ' 条，部分失败: ' . $lastError,
    ];
}

function quickidc_natCheck($params)
{
    $port = (int)quickidc_Post('dport');
    if ($port < 10000 || $port > 65535) {
        return ['status' => 'error', 'msg' => '外网端口范围为 10000-65535'];
    }

    $raw = quickidc_RawNATList($params);
    if ($raw === null) {
        return ['status' => 'error', 'msg' => '获取 NAT 规则失败'];
    }
    foreach ($raw as $rule) {
        if ((int)($rule['wan_port'] ?? 0) === $port) {
            return ['status' => 'success', 'data' => ['available' => false, 'reason' => '该外网端口已被占用']];
        }
    }
    return ['status' => 'success', 'data' => ['available' => true, 'reason' => '']];
}

function quickidc_ipv4Add($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return ['status' => 'error', 'msg' => '实例尚未开通'];
    }

    $limit = (int)quickidc_Opt($params, 'ipv4_limit', 1);
    $listRes = quickidc_PublicIPList($params);
    if (!quickidc_ApiOk($listRes)) {
        return ['status' => 'error', 'msg' => quickidc_ApiMsg($listRes, '获取公网 IPv4 失败')];
    }
    $list = quickidc_MapIPv4List($listRes['data'] ?? []);
    if (count($list) >= $limit) {
        return ['status' => 'error', 'msg' => 'IPv4 绑定数量已达上限（' . $limit . ' 个）'];
    }

    $res = quickidc_Json($params, 'POST', '/api/hosts/' . quickidc_Path($hs) . '/vms/' . quickidc_Path($vm) . '/public_ips', [
        'comment' => quickidc_Post('description'),
    ]);
    if (!quickidc_ApiOk($res)) {
        return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, 'IPv4 绑定添加失败')];
    }

    $addr = is_array($res['data'] ?? null) ? (string)($res['data']['public_addr'] ?? '') : '';
    return ['status' => 'success', 'msg' => $addr !== '' ? '公网 IPv4 分配成功: ' . $addr : 'IPv4 绑定添加成功'];
}

function quickidc_ipv4Del($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    $addr = quickidc_Post('public_ipv4');
    if ($addr === '') {
        $addr = quickidc_Post('public_addr');
    }
    if ($hs === '' || $vm === '' || $addr === '') {
        return ['status' => 'error', 'msg' => '缺少公网 IPv4 地址'];
    }

    $res = quickidc_Json($params, 'DELETE', '/api/hosts/' . quickidc_Path($hs) . '/vms/' . quickidc_Path($vm) . '/public_ips/' . quickidc_Path($addr));
    if (quickidc_ApiOk($res)) {
        return ['status' => 'success', 'msg' => quickidc_ApiMsg($res, 'IPv4 绑定删除成功')];
    }
    return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, 'IPv4 绑定删除失败')];
}

function quickidc_ipv6Add($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return ['status' => 'error', 'msg' => '实例尚未开通'];
    }

    $limit = (int)quickidc_Opt($params, 'ipv6_limit', 1);
    $nicAll = quickidc_RawNicAll($params);
    $current = $nicAll === null ? 0 : count(quickidc_MapIPv6List($nicAll));
    if ($current >= $limit) {
        return ['status' => 'error', 'msg' => 'IPv6 绑定数量已达上限（' . $limit . ' 个）'];
    }

    $res = quickidc_Json($params, 'POST', '/api/client/ipaddr/create/' . quickidc_Path($hs) . '/' . quickidc_Path($vm), [
        'nic_type' => 'pub',
        'mac_addr' => '',
        'ip4_addr' => '',
        'ip6_addr' => '',
        'nic_tips' => quickidc_Post('description'),
    ]);
    if (!quickidc_ApiOk($res)) {
        return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, 'IPv6 绑定添加失败')];
    }

    $nicAll = quickidc_RawNicAll($params);
    if ($nicAll !== null) {
        $list = quickidc_MapIPv6List($nicAll);
        if (count($list) <= $current) {
            return ['status' => 'error', 'msg' => '主控未分配 IPv6 地址，请检查主机公网 IPv6 地址池'];
        }
        $last = end($list);
        if (is_array($last) && !empty($last['public_ipv6'])) {
            return ['status' => 'success', 'msg' => 'IPv6 绑定添加成功: ' . $last['public_ipv6']];
        }
    }

    return ['status' => 'success', 'msg' => 'IPv6 绑定添加成功'];
}

function quickidc_ipv6Del($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return ['status' => 'error', 'msg' => '实例尚未开通'];
    }

    $nicName = quickidc_Post('nic_name');
    $address = quickidc_Post('public_ipv6');
    if ($nicName === '' && $address === '') {
        return ['status' => 'error', 'msg' => '缺少 IPv6 地址或网卡名称'];
    }

    if ($nicName === '' && $address !== '') {
        $nicAll = quickidc_RawNicAll($params);
        if ($nicAll === null) {
            return ['status' => 'error', 'msg' => '获取网卡列表失败'];
        }
        foreach ($nicAll as $name => $nic) {
            if (!is_array($nic)) {
                continue;
            }
            if (strtolower((string)($nic['nic_type'] ?? 'nat')) !== 'pub') {
                continue;
            }
            if (trim((string)($nic['ip6_addr'] ?? '')) === $address) {
                $nicName = (string)$name;
                break;
            }
        }
    }

    if ($nicName === '') {
        return ['status' => 'error', 'msg' => '未找到对应的 IPv6 网卡'];
    }

    $nicAll = quickidc_RawNicAll($params);
    if ($nicAll === null || !isset($nicAll[$nicName])) {
        return ['status' => 'error', 'msg' => '未找到对应的 IPv6 网卡'];
    }
    if (strtolower((string)($nicAll[$nicName]['nic_type'] ?? 'nat')) !== 'pub') {
        return ['status' => 'error', 'msg' => '只能删除独立 IPv6 网卡，不能删除主网卡'];
    }

    $res = quickidc_Json($params, 'DELETE', '/api/client/ipaddr/delete/' . quickidc_Path($hs) . '/' . quickidc_Path($vm) . '/' . quickidc_Path($nicName));
    if (quickidc_ApiOk($res)) {
        return ['status' => 'success', 'msg' => quickidc_ApiMsg($res, 'IPv6 绑定删除成功')];
    }
    return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, 'IPv6 绑定删除失败')];
}

function quickidc_ParseProxyTarget($target)
{
    $target = trim((string)$target);
    $scheme = 'http';
    if (preg_match('#^(https?)://#i', $target, $matches)) {
        $scheme = strtolower($matches[1]);
        $target = substr($target, strlen($matches[0]));
    }
    $target = preg_replace('#/.*$#', '', $target);

    $host = $target;
    $port = $scheme === 'https' ? 443 : 80;

    if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $target, $matches)) {
        $host = $matches[1];
        if (!empty($matches[2])) {
            $port = (int)$matches[2];
        }
    } elseif (substr_count($target, ':') === 1) {
        list($host, $portText) = explode(':', $target, 2);
        $port = (int)$portText;
    }

    if ($port <= 0 || $port > 65535) {
        $port = $scheme === 'https' ? 443 : 80;
    }

    return [trim($host), $port, $scheme];
}

function quickidc_ProxyIsHttps()
{
    $sslEnabled = strtolower(quickidc_Post('ssl_enabled'));
    $enableSsl  = strtolower(quickidc_Post('enable_ssl'));
    return in_array($sslEnabled, ['true', '1', 'on', 'yes'], true)
        || in_array($enableSsl, ['true', '1', 'on', 'yes'], true);
}

function quickidc_proxyAdd($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return ['status' => 'error', 'msg' => '实例尚未开通'];
    }

    $domain = quickidc_Post('domain');
    if ($domain === '') {
        return ['status' => 'error', 'msg' => '请输入域名'];
    }
    if (!preg_match('/^([a-zA-Z0-9]([a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}$/', $domain)) {
        return ['status' => 'error', 'msg' => '域名格式无效'];
    }

    $limit = (int)quickidc_Opt($params, 'proxy_limit', 10);
    $raw = quickidc_RawProxyList($params);
    if ($raw !== null && count($raw) >= $limit) {
        return ['status' => 'error', 'msg' => '反向代理数量已达上限（' . $limit . ' 个）'];
    }

    list($backendHost, $backendPort, $scheme) = quickidc_ParseProxyTarget(quickidc_Post('target'));
    $isHttps = quickidc_ProxyIsHttps() || $scheme === 'https';
    if ($backendHost === '' || in_array(strtolower($backendHost), ['localhost', '127.0.0.1', '::1'], true)) {
        $primary = quickidc_PrimaryIPv4($params);
        if ($primary !== '') {
            $backendHost = $primary;
        }
    }
    if ($backendHost === '') {
        return ['status' => 'error', 'msg' => '无法确定后端地址，请填写目标地址'];
    }

    $res = quickidc_Json($params, 'POST', '/api/client/proxys/create/' . quickidc_Path($hs) . '/' . quickidc_Path($vm), [
        'domain'       => $domain,
        'backend_ip'   => $backendHost,
        'backend_port' => $backendPort,
        'ssl_enabled'  => $isHttps,
        'description'  => quickidc_Post('description'),
    ]);
    if (quickidc_ApiOk($res)) {
        return ['status' => 'success', 'msg' => quickidc_ApiMsg($res, '反向代理添加成功')];
    }
    return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, '反向代理添加失败')];
}

function quickidc_proxyEdit($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return ['status' => 'error', 'msg' => '实例尚未开通'];
    }

    $domain = quickidc_Post('domain');
    if ($domain === '') {
        return ['status' => 'error', 'msg' => '请输入域名'];
    }

    $raw = quickidc_RawProxyList($params);
    if ($raw === null) {
        return ['status' => 'error', 'msg' => '获取反向代理列表失败'];
    }

    $targetIndex = quickidc_Post('proxy_index');
    $index = $targetIndex === '' ? -1 : (int)$targetIndex;
    if ($index < 0 || !isset($raw[$index])) {
        $index = -1;
        foreach ($raw as $i => $item) {
            if ((string)($item['domain'] ?? $item['web_addr'] ?? '') === $domain) {
                $index = $i;
                break;
            }
        }
    }
    if ($index < 0) {
        return ['status' => 'error', 'msg' => '未找到要编辑的反向代理'];
    }

    list($backendHost, $backendPort, $scheme) = quickidc_ParseProxyTarget(quickidc_Post('target'));
    $isHttps = quickidc_ProxyIsHttps() || $scheme === 'https';
    if ($backendHost === '' || in_array(strtolower($backendHost), ['localhost', '127.0.0.1', '::1'], true)) {
        $primary = quickidc_PrimaryIPv4($params);
        if ($primary !== '') {
            $backendHost = $primary;
        }
    }

    $res = quickidc_Json($params, 'PUT', '/api/client/proxys/update/' . quickidc_Path($hs) . '/' . quickidc_Path($vm) . '/' . $index, [
        'domain'       => $domain,
        'backend_ip'   => $backendHost,
        'backend_port' => $backendPort,
        'ssl_enabled'  => $isHttps,
        'description'  => quickidc_Post('description'),
    ]);
    if (quickidc_ApiOk($res)) {
        return ['status' => 'success', 'msg' => quickidc_ApiMsg($res, '反向代理更新成功')];
    }
    return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, '反向代理更新失败')];
}

function quickidc_proxyDel($params)
{
    $hs = quickidc_HostName($params);
    $vm = quickidc_VmUuid($params);
    if ($hs === '' || $vm === '') {
        return ['status' => 'error', 'msg' => '实例尚未开通'];
    }

    $index = quickidc_Post('proxy_index');
    $index = $index === '' ? -1 : (int)$index;
    if ($index < 0) {
        $domain = quickidc_Post('domain');
        if ($domain === '') {
            return ['status' => 'error', 'msg' => '缺少代理索引或域名'];
        }
        $raw = quickidc_RawProxyList($params);
        if ($raw === null) {
            return ['status' => 'error', 'msg' => '获取反向代理列表失败'];
        }
        foreach ($raw as $i => $item) {
            if ((string)($item['domain'] ?? $item['web_addr'] ?? '') === $domain) {
                $index = $i;
                break;
            }
        }
    }
    if ($index < 0) {
        return ['status' => 'error', 'msg' => '未找到要删除的反向代理'];
    }

    $res = quickidc_Json($params, 'DELETE', '/api/client/proxys/delete/' . quickidc_Path($hs) . '/' . quickidc_Path($vm) . '/' . $index);
    if (quickidc_ApiOk($res)) {
        return ['status' => 'success', 'msg' => quickidc_ApiMsg($res, '反向代理删除成功')];
    }
    return ['status' => 'error', 'msg' => quickidc_ApiMsg($res, '反向代理删除失败')];
}

// ============================================================================
// 客户端区域
// ============================================================================

function quickidc_ClientArea($params)
{
    $pages = [
        'info' => [
            'name'     => '实例信息',
            'template' => 'templates/info.html',
        ],
    ];

    if (quickidc_VmId($params) <= 0) {
        return $pages;
    }

    if ((int)quickidc_Opt($params, 'nat_limit', 10) > 0) {
        $pages['nat_acl'] = ['name' => 'NAT 转发', 'template' => 'templates/nat.html'];
    }
    if ((int)quickidc_Opt($params, 'ipv4_limit', 1) > 0) {
        $pages['ipv4_acl'] = ['name' => '公网 IPv4', 'template' => 'templates/ipv4.html'];
    }
    if ((int)quickidc_Opt($params, 'ipv6_limit', 1) > 0) {
        $pages['ipv6_acl'] = ['name' => '公网 IPv6', 'template' => 'templates/ipv6.html'];
    }
    if ((int)quickidc_Opt($params, 'proxy_limit', 10) > 0) {
        $pages['proxy_acl'] = ['name' => '反向代理', 'template' => 'templates/proxy.html'];
    }

    return $pages;
}

function quickidc_ClientAreaOutput($params, $key)
{
    $vm = quickidc_VmUuid($params);
    $error = '';
    if ($vm === '') {
        $error = '实例尚未开通';
    }

    if ($key === 'info') {
        $vars = [
            'vm_uuid'       => $vm,
            'status_text'   => '未开通',
            'status_class'  => 'unknown',
            'os'            => quickidc_Opt($params, 'image', ''),
            'cpu'           => quickidc_Opt($params, 'cpus', '1'),
            'memory'        => quickidc_FormatMB(quickidc_Opt($params, 'memory', 1024)),
            'disk'          => quickidc_FormatMB(quickidc_Opt($params, 'disk', 8192)),
            'speed_u'       => quickidc_Opt($params, 'egress', '100'),
            'speed_d'       => quickidc_Opt($params, 'ingress', '100'),
            'traffic_used'  => '—',
            'traffic_limit' => ((int)quickidc_Opt($params, 'traffic_limit', 102400) > 0)
                ? quickidc_FormatMB(quickidc_Opt($params, 'traffic_limit', 102400))
                : '不限',
            'ipv4'          => '',
            'ipv6'          => '',
            'username'      => 'root',
            'password'      => $vm !== '' ? (string)($params['password'] ?? '') : '',
            'console_url'   => '',
            'console_error' => '',
            'jump_url'      => '',
            'error_msg'     => $error,
        ];

        if ($vm !== '') {
            $detail = quickidc_FetchDetail($params);
            if (quickidc_ApiOk($detail)) {
                $config = is_array($detail['data']['config'] ?? null) ? $detail['data']['config'] : [];
                $statusItem = (isset($detail['data']['status'][0]) && is_array($detail['data']['status'][0]))
                    ? $detail['data']['status'][0] : [];

                $power = quickidc_Status($params);
                if (isset($power['data'])) {
                    $vars['status_text']  = $power['data']['des'] ?? '未知';
                    $vars['status_class'] = $power['data']['status'] ?? 'unknown';
                } elseif (isset($power['msg'])) {
                    $vars['error_msg'] = $power['msg'];
                }

                $linkOs = (string)quickidc_HostLinkField($params, 'os', '');
                if ($linkOs !== '') {
                    $vars['os'] = $linkOs;
                } elseif (isset($config['os_name']) && $config['os_name'] !== '') {
                    $vars['os'] = (string)$config['os_name'];
                }
                $vars['cpu']      = (int)($config['cpu_num'] ?? $vars['cpu']);
                $vars['memory']   = quickidc_FormatMB((int)($config['mem_num'] ?? 0));
                $vars['disk']     = quickidc_FormatMB((int)($config['hdd_num'] ?? 0));
                $vars['speed_u']  = (int)($config['speed_u'] ?? $vars['speed_u']);
                $vars['speed_d']  = (int)($config['speed_d'] ?? $vars['speed_d']);

                $trafficLimit = (int)($config['flu_num'] ?? 0);
                $vars['traffic_limit'] = $trafficLimit > 0 ? quickidc_FormatMB($trafficLimit) : '不限';
                $trafficUsed = (int)($statusItem['flu_usage'] ?? 0);
                $vars['traffic_used'] = quickidc_FormatMB($trafficUsed);

                $ips = quickidc_GetContainerIPs($params, $detail);
                $vars['ipv4'] = implode(', ', $ips['ipv4']);
                $vars['ipv6'] = implode(', ', $ips['ipv6']);

                $vars['username'] = (string)quickidc_HostLinkField($params, 'username', 'root');

                if (($vars['status_class'] === 'on')) {
                    $remote = quickidc_Json($params, 'GET', '/api/client/remote/' . quickidc_Path(quickidc_HostName($params)) . '/' . quickidc_Path($vm));
                    if (quickidc_ApiOk($remote)) {
                        $remoteData = is_array($remote['data'] ?? null) ? $remote['data'] : [];
                        $console = (string)($remoteData['console_url'] ?? $remoteData['url'] ?? '');
                        if ($console !== '') {
                            if (!preg_match('#^https?://#i', $console)) {
                                $base = quickidc_BaseUrl($params);
                                if ($base !== '') {
                                    $console = $base . '/' . ltrim($console, '/');
                                }
                            }
                            $vars['console_url'] = $console;
                        } else {
                            $vars['console_error'] = (string)($remoteData['console_error'] ?? '');
                        }
                    } else {
                        $vars['console_error'] = quickidc_ApiMsg($remote, '获取控制台失败');
                    }
                } else {
                    $vars['console_error'] = '虚拟机未运行';
                }

                $temp = quickidc_Json($params, 'GET', '/api/client/temptoken/' . quickidc_Path(quickidc_HostName($params)) . '/' . quickidc_Path($vm));
                if (quickidc_ApiOk($temp)) {
                    $tempData = is_array($temp['data'] ?? null) ? $temp['data'] : [];
                    $token = (string)($tempData['temp_token'] ?? $tempData['token'] ?? '');
                    $jump  = (string)($tempData['jump_url'] ?? $tempData['login_url'] ?? '');
                    if ($jump === '' && $token !== '') {
                        $jump = '/api/client/templogin?token=' . urlencode($token);
                    }
                    if ($jump !== '' && !preg_match('#^https?://#i', $jump)) {
                        $base = quickidc_BaseUrl($params);
                        if ($base !== '') {
                            $jump = $base . '/' . ltrim($jump, '/');
                        }
                    }
                    $vars['jump_url'] = $jump;
                }
            } else {
                $vars['error_msg'] = quickidc_ApiMsg($detail, '获取实例信息失败');
            }
        }

        return ['template' => 'templates/info.html', 'vars' => $vars];
    }

    if ($key === 'nat_acl') {
        $list = [];
        $rawCount = 0;
        if ($vm !== '' && $error === '') {
            $raw = quickidc_RawNATList($params);
            if ($raw === null) {
                $error = '获取 NAT 规则失败';
            } else {
                $rawCount = count($raw);
                $list = quickidc_MapNATList($raw);
            }
        }
        return [
            'template' => 'templates/nat.html',
            'vars'     => [
                'list'          => $list,
                'nat_limit'     => (int)quickidc_Opt($params, 'nat_limit', 10),
                'current_count' => $rawCount,
                'error_msg'     => $error,
            ],
        ];
    }

    if ($key === 'ipv4_acl') {
        $list = [];
        if ($vm !== '' && $error === '') {
            $res = quickidc_PublicIPList($params);
            if (!quickidc_ApiOk($res)) {
                $error = quickidc_ApiMsg($res, '获取公网 IPv4 失败');
            } else {
                $list = quickidc_MapIPv4List($res['data'] ?? []);
            }
        }
        return [
            'template' => 'templates/ipv4.html',
            'vars'     => [
                'list'          => $list,
                'ipv4_limit'    => (int)quickidc_Opt($params, 'ipv4_limit', 1),
                'current_count' => count($list),
                'error_msg'     => $error,
            ],
        ];
    }

    if ($key === 'ipv6_acl') {
        $list = [];
        if ($vm !== '' && $error === '') {
            $raw = quickidc_RawNicAll($params);
            if ($raw === null) {
                $error = '获取公网 IPv6 失败';
            } else {
                $list = quickidc_MapIPv6List($raw);
            }
        }
        return [
            'template' => 'templates/ipv6.html',
            'vars'     => [
                'list'          => $list,
                'ipv6_limit'    => (int)quickidc_Opt($params, 'ipv6_limit', 1),
                'current_count' => count($list),
                'error_msg'     => $error,
            ],
        ];
    }

    if ($key === 'proxy_acl') {
        $list = [];
        if ($vm !== '' && $error === '') {
            $raw = quickidc_RawProxyList($params);
            if ($raw === null) {
                $error = '获取反向代理失败';
            } else {
                $list = quickidc_MapProxyList($raw);
            }
        }
        return [
            'template' => 'templates/proxy.html',
            'vars'     => [
                'list'          => $list,
                'proxy_limit'   => (int)quickidc_Opt($params, 'proxy_limit', 10),
                'current_count' => count($list),
                'error_msg'     => $error,
            ],
        ];
    }

    return '';
}

function quickidc_AllowFunction()
{
    return [
        'client' => [
            'natAdd', 'natDel', 'natCheck',
            'ipv4Add', 'ipv4Del',
            'ipv6Add', 'ipv6Del',
            'proxyAdd', 'proxyEdit', 'proxyDel',
        ],
        'admin' => [],
    ];
}
