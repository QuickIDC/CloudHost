<?php

use app\common\logic\RunMap;
use app\common\model\HostModel;
use think\Db;

define('IDCSERVER_DEBUG', false);

// 调试日志输出函数（不记录 Token / 密码等敏感字段）
function idcserver_debug($message, $data = null) {
    if (!IDCSERVER_DEBUG) return;
    if (is_array($data)) {
        foreach (['accesshash', 'serveraccesshash', 'password', 'serverpassword'] as $key) {
            if (isset($data[$key])) $data[$key] = '***';
        }
    }
    $log = '[IDCSERVER] ' . $message;
    if ($data !== null) {
        $log .= ' | Data: ' . json_encode($data, JSON_UNESCAPED_UNICODE);
    }
    error_log($log);
}

// ============================================================================
// HTTP / CSRF 基础能力
//
// Go 版主控对所有非 GET 请求启用了 CSRF 校验（即使使用 Bearer Token），
// 因此插件必须先取 /api/csrf-token，再在写请求里带 X-CSRF-Token。
// ============================================================================

function idcserver_isSecure($params)
{
    $value = strtolower(trim((string)($params['server_secure'] ?? $params['serversecure'] ?? '')));
    return in_array($value, ['on', '1', 'true', 'yes', 'https'], true);
}

function idcserver_buildBaseUrl($params)
{
    // 与原插件保持一致：优先使用服务器 IP，未填写时再回落到主机名
    $host = trim((string)($params['server_ip'] ?? $params['serverip'] ?? ''));
    if ($host === '') {
        $host = trim((string)($params['serverhostname'] ?? ''));
    }
    $host = preg_replace('#^https?://#i', '', $host);
    $host = rtrim($host, '/');
    if ($host === '') {
        return '';
    }

    $port = trim((string)($params['port'] ?? $params['serverport'] ?? ''));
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

    $base = (idcserver_isSecure($params) ? 'https' : 'http') . '://' . $hostOnly;
    if ($port !== '') {
        $base .= ':' . $port;
    }
    return $base;
}

function idcserver_path($value)
{
    return rawurlencode((string)$value);
}

// 发送原始请求，返回 [解析后的数组|null, HTTP 状态码, 原始响应, curl 错误码]
function idcserver_rawRequest($params, $method, $path, $payload = null, $contentType = 'application/json', $extraHeaders = [])
{
    $baseUrl = idcserver_buildBaseUrl($params);
    if (preg_match('#^https?://#i', $path)) {
        $url = $path;
    } else {
        if ($baseUrl === '') {
            return [null, 0, null, 6]; // CURLE_COULDNT_RESOLVE_HOST
        }
        $url = $baseUrl . '/' . ltrim($path, '/');
    }

    $headers = ['Accept: application/json'];
    $token = trim((string)($params['accesshash'] ?? ''));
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
        CURLOPT_TIMEOUT        => 30,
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
        idcserver_debug('请求失败', ['url' => $url, 'errno' => $errno, 'error' => $error]);
        return [null, 0, null, $errno];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        $decoded = null;
    }
    idcserver_debug('请求完成', [
        'method' => strtoupper($method),
        'url'    => $url,
        'http'   => $httpCode,
        'code'   => isset($decoded['code']) ? $decoded['code'] : null,
    ]);

    return [$decoded, $httpCode, $raw, 0];
}

function idcserver_csrfToken($params, $force = false)
{
    static $cache = [];
    $key = idcserver_buildBaseUrl($params) . '|' . trim((string)($params['accesshash'] ?? ''));
    if (!$force && !empty($cache[$key])) {
        return $cache[$key];
    }

    list($decoded) = idcserver_rawRequest($params, 'GET', '/api/csrf-token', null, 'application/json');
    if (is_array($decoded) && !empty($decoded['csrf_token'])) {
        $cache[$key] = $decoded['csrf_token'];
        return $cache[$key];
    }

    return '';
}

function idcserver_normalizeResponse($decoded, $httpCode)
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

// 统一请求入口：自动处理 CSRF、TLS、JSON 解码与 403 重试
function idcserver_http($params, $method, $path, $payload = null, $contentType = 'application/json')
{
    $method = strtoupper($method);
    $needsCsrf = !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    $headers = [];

    if ($needsCsrf) {
        $csrf = idcserver_csrfToken($params);
        if ($csrf !== '') {
            $headers[] = 'X-CSRF-Token: ' . $csrf;
        }
    }

    list($decoded, $httpCode, $raw, $errno) = idcserver_rawRequest(
        $params, $method, $path, $payload, $contentType, $headers
    );
    if ($errno) {
        return null;
    }

    // CSRF Token 可能因主控重启而失效，重取一次再重试
    if ($needsCsrf && $httpCode === 403 && is_string($raw) && stripos($raw, 'CSRF') !== false) {
        $csrf = idcserver_csrfToken($params, true);
        if ($csrf !== '') {
            list($decoded, $httpCode) = idcserver_rawRequest(
                $params, $method, $path, $payload, $contentType, ['X-CSRF-Token: ' . $csrf]
            );
        }
    }

    return idcserver_normalizeResponse($decoded, $httpCode);
}

function idcserver_hostName($params)
{
    $name = trim((string)($params['configoptions']['host_name'] ?? ''));
    return $name !== '' ? $name : 'default';
}

function idcserver_vmUuid($params)
{
    return trim((string)($params['domain'] ?? ''));
}

function idcserver_outputJson($payload)
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
    echo json_encode($payload);
    exit;
}

// 插件元数据信息
function idcserver_MetaData()
{
    return [
        'DisplayName' => '魔方财务-QuickIDC对接模块',
        'APIVersion'  => '0.0.1',
        'HelpDoc'     => 'https://github.com/QuickIDC/CloudHost',
    ];
}

// 产品配置选项定义
function idcserver_ConfigOptions()
{
    return [
        // 基础配置
        'host_name' => [
            'type'        => 'text',
            'name'        => '主机名称',
            'description' => 'QuickIDC的主机名',
            'default'     => 'server01',
            'key'         => 'host_name',
        ],
        'image' => [
            'type'        => 'text',
            'name'        => '默认镜像',
            'description' => '镜像名如debian12',
            'default'     => 'debian12',
            'key'         => 'image',
        ],
        // CPU
        'cpus' => [
            'type'        => 'text',
            'name'        => 'CPU数量',
            'description' => 'CPU 分配核心数量',
            'default'     => '1',
            'key'         => 'cpus',
        ],
        'cpu_allowance' => [
            'type'        => 'text',
            'name'        => 'CPU配额',
            'description' => 'CPU 可用的百分比',
            'default'     => '0',
            'key'         => 'cpu_allowance',
        ],
        // 内存/显存
        'memory' => [
            'type'        => 'text',
            'name'        => '内存(MB)',
            'description' => '内存大小(单位MB)',
            'default'     => '1024',
            'key'         => 'memory',
        ],
        'gpu_mem' => [
            'type'        => 'text',
            'name'        => '显存(MB)',
            'description' => '显存大小(单位MB)',
            'default'     => '16',
            'key'         => 'gpu_mem',
        ],
        // 系统硬盘
        'disk' => [
            'type'        => 'text',
            'name'        => '硬盘(MB)',
            'description' => '硬盘容量(单位MB)',
            'default'     => '10240',
            'key'         => 'disk',
        ],
        'disk_io_limit' => [
            'type'        => 'text',
            'name'        => '硬盘(IO)',
            'description' => '硬盘IOPS(IO每秒)',
            'default'     => '10000',
            'key'         => 'disk_io_limit',
        ],
        // 带宽
        'egress' => [
            'type'        => 'text',
            'name'        => '上行(Mbps)',
            'description' => '上传的速度(Mbps)',
            'default'     => '100',
            'key'         => 'egress',
        ],
        'ingress' => [
            'type'        => 'text',
            'name'        => '下行(Mbps)',
            'description' => '下载的速度(Mbps)',
            'default'     => '100',
            'key'         => 'ingress',
        ],
        // 网络配额
        'nat_limit' => [
            'type'        => 'text',
            'name'        => 'NAT端口数',
            'description' => 'NAT 端口可用数量',
            'default'     => '100',
            'key'         => 'nat_limit',
        ],
        'proxy_limit' => [
            'type'        => 'text',
            'name'        => 'WEB代理数',
            'description' => 'WEB 反向代理数量',
            'default'     => '100',
            'key'         => 'proxy_limit',
        ],
        // IP配额
        'ipv4_limit' => [
            'type'        => 'text',
            'name'        => 'IPv4个数',
            'description' => 'IPv4地址数量上限',
            'default'     => '1',
            'key'         => 'ipv4_limit',
        ],
        'ipv6_limit' => [
            'type'        => 'text',
            'name'        => 'IPv6个数',
            'description' => 'IPv6地址数量上限',
            'default'     => '1',
            'key'         => 'ipv6_limit',
        ],
        // 备份/ISO
        'bak_num' => [
            'type'        => 'text',
            'name'        => '备份数量',
            'description' => '允许最大备份数量',
            'default'     => '1',
            'key'         => 'bak_num',
        ],
        'iso_num' => [
            'type'        => 'text',
            'name'        => '镜像数量',
            'description' => '允许挂载镜像数量',
            'default'     => '1',
            'key'         => 'iso_num',
        ],
        // 流量
        'traffic_limit' => [
            'type'        => 'text',
            'name'        => '月流量(MB)',
            'description' => '流量限制(单位MB)',
            'default'     => '102400',
            'key'         => 'traffic_limit',
        ],
        'flu_rst' => [
            'type'        => 'text',
            'name'        => '流量规则',
            'description' => '重置天,限速(M),0',
            'default'     => '31,10,0',
            'key'         => 'flu_rst',
        ],
        // PCIe/USB
        'pci_ids' => [
            'type'        => 'text',
            'name'        => '分配PCI 设备ID',
            'description' => '分配设备ID或MDEV',
            'default'     => '',
            'key'         => 'pci_ids',
        ],
        'usb_ids' => [
            'type'        => 'text',
            'name'        => '分配USB 设备ID',
            'description' => '分配设备 VID:PID',
            'default'     => '',
            'key'         => 'usb_ids',
        ],
        // 数据盘
        'dat_num' => [
            'type'        => 'text',
            'name'        => '数据盘数量(个)',
            'description' => '允许最大数据盘数',
            'default'     => '0',
            'key'         => 'dat_num',
        ],
        'dat_all' => [
            'type'        => 'text',
            'name'        => '数据盘合计(MB)',
            'description' => '总共容量上限(MB)',
            'default'     => '0',
            'key'         => 'dat_all',
        ],
        // 可选：主控套餐名。填写后资源规格与配额以主控套餐为准
        'plan_name' => [
            'type'        => 'text',
            'name'        => '主控套餐名称',
            'description' => '可选。填写后 CPU/内存/磁盘与配额以主控套餐为准',
            'default'     => '',
            'key'         => 'plan_name',
        ],
    ];
}

// 测试API连接
function idcserver_TestLink($params)
{
    idcserver_debug('开始测试API连接', $params);

    $data = [
        'url'  => '/api/system/stats',
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ];

    $res = idcserver_Curl($params, $data, 'GET');


    if ($res === null) {
        return [
            'status' => 200,
            'data'   => [
                'server_status' => 0,
                'msg'           => "连接失败: 无法连接到服务器"
            ]
        ];
    } elseif (isset($res['error'])) {
        return [
            'status' => 200,
            'data'   => [
                'server_status' => 0,
                'msg'           => "连接失败: " . $res['error']
            ]
        ];
    } elseif (isset($res['code']) && $res['code'] == 200) {
        return [
            'status' => 200,
            'data'   => [
                'server_status' => 1,
                'msg'           => "连接成功"
            ]
        ];
    } elseif (isset($res['lxd_version'])) {
        return [
            'status' => 200,
            'data'   => [
                'server_status' => 1,
                'msg'           => "连接成功"
            ]
        ];
    } elseif (isset($res['code'])) {
        return [
            'status' => 200,
            'data'   => [
                'server_status' => 0,
                'msg'           => "连接失败: " . ($res['msg'] ?? '服务器返回错误')
            ]
        ];
    } else {
        return [
            'status' => 200,
            'data'   => [
                'server_status' => 0,
                'msg'           => "连接失败: 响应格式异常"
            ]
        ];
    }
}

// 客户区页面定义
function idcserver_ClientArea($params)
{
    $pages = [
        'info'      => ['name' => '产品信息'],
        'nat_acl'   => ['name' => 'NAT转发'],
        'ipv4_acl'  => ['name' => 'IPv4绑定'],
        'ipv6_acl'  => ['name' => 'IPv6绑定'],
        'proxy_acl' => ['name' => '反向代理'],
    ];

    return $pages;
}

// 允许客户端调用的函数列表（覆盖原有定义，移至此处）
// 注意：idcserver_AllowFunction 在下方保留原定义

// 客户区输出处理
function idcserver_ClientAreaOutput($params, $key)
{
    idcserver_debug('ClientAreaOutput调用', ['key' => $key, 'action' => $_GET['action'] ?? null]);

    if (isset($_GET['action']) && $_GET['action'] !== '') {
        if (!is_string($_GET['action'])) {
            idcserver_outputJson(['code' => 400, 'msg' => '参数错误']);
        }
        $action  = (string)$_GET['action'];
        $hs_name = idcserver_hostName($params);
        $vm_uuid = idcserver_vmUuid($params);

        if ($vm_uuid === '') {
            idcserver_outputJson(['code' => 400, 'msg' => '容器域名未设置']);
        }

        if ($action === 'natcheck') {
            idcserver_outputJson(idcserver_natcheck($params));
        }

        if ($action === 'proxycheck') {
            idcserver_outputJson(idcserver_proxycheck($params));
        }

        // 获取临时凭据，用于跳转到 QuickIDC 管理页面
        if ($action === 'get_temp_token' || $action === 'openidc_manage') {
            idcserver_outputJson(idcserver_getTempToken($params));
        }

        // 电源控制操作：Go 版同时接受语义值与 S_/H_/A_ 指令
        if (in_array($action, ['on', 'off', 'reboot', 'suspend', 'unsuspend'], true)) {
            $powerMap = [
                'on'        => 'S_START',
                'off'       => 'H_CLOSE',
                'reboot'    => 'S_RESET',
                'suspend'   => 'A_PAUSE',
                'unsuspend' => 'A_WAKED',
            ];
            $powerRes = idcserver_JSONCurl($params, [
                'url'  => '/api/client/powers/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
                'type' => 'application/json',
                'data' => ['action' => $powerMap[$action]],
            ], 'POST');
            idcserver_outputJson(isset($powerRes['code']) && $powerRes['code'] == 200
                ? ['status' => 'success', 'msg' => $powerRes['msg'] ?? '操作成功']
                : ['status' => 'error', 'msg' => $powerRes['msg'] ?? '操作失败']);
        }

        // VNC 控制台
        if ($action === 'vnc') {
            idcserver_outputJson(idcserver_vnc($params));
        }

        switch ($action) {
            case 'getinfo':
            case 'getstats':
            case 'gettraffic':
            case 'getinfoall':
                $res = idcserver_fetchDetail($params);
                break;

            case 'natlist':
                $res = idcserver_Curl($params, [
                    'url'  => '/api/client/natget/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
                    'type' => 'application/x-www-form-urlencoded',
                    'data' => [],
                ], 'GET');
                break;

            case 'ipv4list':
                $res = idcserver_publicIPList($params);
                break;

            case 'ipv6list':
                $res = idcserver_Curl($params, [
                    'url'  => '/api/client/ipaddr/detail/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
                    'type' => 'application/x-www-form-urlencoded',
                    'data' => [],
                ], 'GET');
                break;

            case 'proxylist':
                $res = idcserver_Curl($params, [
                    'url'  => '/api/client/proxys/detail/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
                    'type' => 'application/x-www-form-urlencoded',
                    'data' => [],
                ], 'GET');
                break;

            default:
                idcserver_outputJson(['code' => 400, 'msg' => '不支持的操作: ' . $action]);
        }

        if ($res === null) {
            $res = ['code' => 500, 'msg' => '连接服务器失败'];
        } elseif (!is_array($res)) {
            $res = ['code' => 500, 'msg' => '服务器返回了无效的响应格式'];
        } else {
            $res = idcserver_TransformAPIResponse($action, $res);
        }

        idcserver_outputJson($res);
    }

    if ($key === 'info') {
        return [
            'template' => 'templates/info.html',
            'vars'     => [],
        ];
    }

    if ($key === 'nat_acl') {
        $hs_name = idcserver_hostName($params);
        $vm_uuid = idcserver_vmUuid($params);

        $res = idcserver_Curl($params, [
            'url'  => '/api/client/natget/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
            'type' => 'application/x-www-form-urlencoded',
            'data' => [],
        ], 'GET');

        $nat_limit = intval($params['configoptions']['nat_limit'] ?? 5);
        $rawNat    = is_array($res['data'] ?? null) ? $res['data'] : [];
        $current_count = count($rawNat);

        return [
            'template' => 'templates/nat.html',
            'vars'     => [
                'list'            => idcserver_mapNATList($rawNat),
                'msg'             => $res['msg'] ?? '',
                'nat_limit'       => $nat_limit,
                'current_count'   => $current_count,
                'remaining_count' => max(0, $nat_limit - $current_count),
                'udp_enabled'     => false, // Go 版由爱快统一下发 TCP+UDP，界面按 TCP 展示
                'nat_enabled'     => true,
            ],
        ];
    }

    if ($key === 'ipv4_acl') {
        $res = idcserver_publicIPList($params);
        $list = idcserver_mapIPv4List($res['data'] ?? []);

        $ipv4_limit    = intval($params['configoptions']['ipv4_limit'] ?? 1);
        $current_count = count($list);

        return [
            'template' => 'templates/ipv4.html',
            'vars'     => [
                'list'              => $list,
                'msg'               => $res['msg'] ?? '',
                'ipv4_limit'        => $ipv4_limit,
                'current_count'     => $current_count,
                'remaining_count'   => max(0, $ipv4_limit - $current_count),
                'container_name'    => idcserver_vmUuid($params),
                'ipv4_enabled'      => true,
                'ipv4_allow_delete' => true,
            ],
        ];
    }

    if ($key === 'ipv6_acl') {
        $hs_name = idcserver_hostName($params);
        $vm_uuid = idcserver_vmUuid($params);

        $res = idcserver_Curl($params, [
            'url'  => '/api/client/ipaddr/detail/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
            'type' => 'application/x-www-form-urlencoded',
            'data' => [],
        ], 'GET');

        $list = idcserver_mapIPv6List($res['data'] ?? []);
        $ipv6_limit    = intval($params['configoptions']['ipv6_limit'] ?? 1);
        $current_count = count($list);

        return [
            'template' => 'templates/ipv6.html',
            'vars'     => [
                'list'              => $list,
                'msg'               => $res['msg'] ?? '',
                'ipv6_limit'        => $ipv6_limit,
                'current_count'     => $current_count,
                'remaining_count'   => max(0, $ipv6_limit - $current_count),
                'container_name'    => idcserver_vmUuid($params),
                'ipv6_enabled'      => true,
                'ipv6_allow_delete' => true,
            ],
        ];
    }

    if ($key === 'proxy_acl') {
        $proxy_enabled = ($params['configoptions']['proxy_enabled'] ?? 'false') === 'true';

        $hs_name = idcserver_hostName($params);
        $vm_uuid = idcserver_vmUuid($params);

        $res = idcserver_Curl($params, [
            'url'  => '/api/client/proxys/detail/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
            'type' => 'application/x-www-form-urlencoded',
            'data' => [],
        ], 'GET');

        $list = idcserver_mapProxyList($res['data'] ?? []);
        $proxy_limit   = intval($params['configoptions']['proxy_limit'] ?? 1);
        $current_count = count($list);

        return [
            'template' => 'templates/proxy.html',
            'vars'     => [
                'list'            => $list,
                'msg'             => $res['msg'] ?? '',
                'proxy_limit'     => $proxy_limit,
                'current_count'   => $current_count,
                'remaining_count' => max(0, $proxy_limit - $current_count),
                'container_name'  => idcserver_vmUuid($params),
                'proxy_enabled'   => $proxy_enabled,
            ],
        ];
    }
}

function idcserver_fetchDetail($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    return idcserver_Curl($params, [
        'url'  => '/api/client/detail/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'GET');
}

// 公网 IPv4（Go 版 /api/hosts/:hs/vms/:vm/public_ips，1:1 NAT 绑定）
function idcserver_publicIPList($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    return idcserver_Curl($params, [
        'url'  => '/api/hosts/' . idcserver_path($hs_name) . '/vms/' . idcserver_path($vm_uuid) . '/public_ips',
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'GET');
}

function idcserver_collectIPs($params)
{
    $publicV4  = [];
    $privateV4 = [];
    $publicV6  = [];
    $privateV6 = [];

    // 公网 IPv4（1:1 NAT 绑定）优先
    $publicRes = idcserver_publicIPList($params);
    if (isset($publicRes['code']) && $publicRes['code'] == 200 && is_array($publicRes['data'] ?? null)) {
        foreach ($publicRes['data'] as $binding) {
            $addr = trim((string)($binding['public_addr'] ?? ''));
            if ($addr !== '') $publicV4[] = $addr;
        }
    }

    $detail = idcserver_fetchDetail($params);
    if (isset($detail['code']) && $detail['code'] == 200 && isset($detail['data']['config']['nic_all'])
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

function idcserver_getContainerIPs($params, $hostname)
{
    if (trim((string)$hostname) !== '') {
        $params['domain'] = trim((string)$hostname);
    }
    $ips = idcserver_collectIPs($params);

    // 主 IP：公网 IPv4 → 公网 IPv6 → 节点 IP（NAT 场景）→ 内网地址
    $dedicatedip = '';
    if (!empty($ips['public_v4'])) {
        $dedicatedip = $ips['public_v4'][0];
    } elseif (!empty($ips['public_v6'])) {
        $dedicatedip = $ips['public_v6'][0];
    } elseif (!empty($params['server_ip'] ?? '')) {
        $dedicatedip = trim((string)$params['server_ip']);
    } elseif (!empty($ips['private_v4'])) {
        $dedicatedip = $ips['private_v4'][0];
    } elseif (!empty($ips['private_v6'])) {
        $dedicatedip = $ips['private_v6'][0];
    }

    // 附加 IP：其余公网地址（不把内网地址暴露给客户）
    $assigned = [];
    foreach (array_merge($ips['public_v4'], $ips['public_v6']) as $addr) {
        if ($addr !== $dedicatedip) $assigned[] = $addr;
    }

    return [
        'dedicatedip' => $dedicatedip,
        'assignedips' => implode("\n", array_values(array_unique($assigned))),
        'ipv4'        => $ips['ipv4'],
        'ipv6'        => $ips['ipv6'],
    ];
}

function idcserver_primaryIPv4($params, $detail = null)
{
    if ($detail === null) {
        $detail = idcserver_fetchDetail($params);
    }
    if (!isset($detail['code']) || $detail['code'] != 200) {
        return '';
    }
    $nicAll = $detail['data']['config']['nic_all'] ?? [];
    if (!is_array($nicAll)) {
        return '';
    }
    foreach ($nicAll as $nic) {
        $addr = trim((string)($nic['ip4_addr'] ?? ''));
        if ($addr !== '') {
            return $addr;
        }
    }
    return '';
}

function idcserver_getIndependentIPv4List($params)
{
    $res = idcserver_publicIPList($params);
    $result = [];
    if (isset($res['code']) && $res['code'] == 200 && is_array($res['data'] ?? null)) {
        foreach ($res['data'] as $item) {
            $addr = trim((string)($item['public_addr'] ?? ''));
            if ($addr !== '') $result[] = $addr;
        }
    }
    return $result;
}

function idcserver_getIndependentIPv6List($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $res = idcserver_Curl($params, [
        'url'  => '/api/client/ipaddr/detail/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'GET');

    $result = [];
    if (isset($res['code']) && $res['code'] == 200 && is_array($res['data'] ?? null)) {
        foreach ($res['data'] as $nic) {
            $addr = trim((string)($nic['ip6_addr'] ?? ''));
            if ($addr !== '' && strtolower((string)($nic['nic_type'] ?? 'nat')) === 'pub') {
                $result[] = $addr;
            }
        }
    }
    return $result;
}

function idcserver_formatMB($mb)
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

function idcserver_percent($used, $total)
{
    $total = (float)$total;
    if ($total <= 0) {
        return 0;
    }
    return round(((float)$used / $total) * 100, 1);
}

// NAT 列表映射：Go 只存单端口规则，这里把连续端口合并成模板支持的范围展示
function idcserver_mapNATList($raw)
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
            'external_port'      => $group['wan_start'],
            'internal_port'      => $group['lan_start'],
            'external_port_end'  => $isRange ? $group['wan_end'] : 0,
            'internal_port_end'  => $isRange ? $group['lan_end'] : 0,
            'protocol'           => 'tcp',
            'status'             => 'active',
            'description'        => $group['tips'],
            'rule_index'         => $group['indexes'][0],
            'rule_indexes'       => $group['indexes'],
        ];
    }

    return $list;
}

// Go 版公网 IPv4 绑定（PublicIPBinding）→ IPv4 页面字段
function idcserver_mapIPv4List($raw)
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
            'public_addr' => $addr,
            'lan_addr'    => (string)($item['lan_addr'] ?? ''),
            'mac_addr'    => (string)($item['mac_addr'] ?? ''),
            'status'      => 'active',
            'description' => (string)($item['comment'] ?? ''),
            'created_at'  => (string)($item['created_at'] ?? ''),
        ];
    }

    return $list;
}

// Go 版独立 IPv6：nic_type=pub 的额外网卡
function idcserver_mapIPv6List($raw)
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
        if ($addr === '') {
            continue;
        }
        if (strtolower((string)($nic['nic_type'] ?? 'nat')) !== 'pub') {
            continue;
        }
        $list[] = [
            'public_ipv6' => $addr,
            'nic_name'    => (string)$nicName,
            'nic_index'   => (string)$nicName,
            'mac_addr'    => (string)($nic['mac_addr'] ?? ''),
            'status'      => 'active',
            'description' => (string)($nic['nic_tips'] ?? ''),
        ];
    }

    return $list;
}

// Go 版反向代理 → 页面字段（模板按 container_port 展示后端端口）
function idcserver_mapProxyList($raw)
{
    if (!is_array($raw)) {
        return [];
    }

    $list = [];
    foreach ($raw as $index => $item) {
        if (!is_array($item)) {
            continue;
        }
        $list[] = [
            'domain'         => (string)($item['domain'] ?? $item['web_addr'] ?? ''),
            'container_port' => (int)($item['backend_port'] ?? $item['lan_port'] ?? 80),
            'backend_ip'     => (string)($item['backend_ip'] ?? $item['lan_addr'] ?? ''),
            'ssl_enabled'    => !empty($item['ssl_enabled']) || !empty($item['is_https']),
            'ssl_type'       => 'none',
            'status'         => 'active',
            'description'    => (string)($item['description'] ?? $item['web_tips'] ?? ''),
            'proxy_index'    => (int)($item['proxy_index'] ?? $index),
            'proxy_id'       => (int)($item['proxy_index'] ?? $index),
        ];
    }

    return $list;
}

// 允许客户端调用的函数列表
function idcserver_AllowFunction()
{
    return [
        'client' => ['natadd', 'natdel', 'natlist', 'natcheck', 'ipv4add', 'ipv4del', 'ipv4list', 'ipv6add', 'ipv6del', 'ipv6list', 'proxyadd', 'proxyedit', 'proxydel', 'proxylist', 'proxycheck', 'openidc_manage', 'on', 'off', 'reboot', 'suspend', 'unsuspend', 'vnc'],
    ];
}

// 订单核验（风控检查），返回通过则自动开通
function idcserver_FraudCheck($params)
{
    return ['status' => 'success', 'msg' => '核验通过'];
}

// 获取临时凭据（内部函数，供 ClientAreaOutput 调用）
function idcserver_getTempToken($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    if ($vm_uuid === '') {
        return ['code' => 400, 'msg' => '容器域名未设置'];
    }

    $res = idcserver_Curl($params, [
        'url'  => '/api/client/temptoken/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'GET');

    if ($res === null) {
        return ['code' => 500, 'msg' => '连接QuickIDC服务器失败'];
    }

    if (isset($res['code']) && $res['code'] == 200) {
        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        // Go 版同时返回 temp_token（Python 兼容）与 token（历史字段）
        $tempToken = (string)($data['temp_token'] ?? $data['token'] ?? '');
        if ($tempToken === '') {
            return ['code' => 500, 'msg' => $res['msg'] ?? '服务器未返回临时凭据'];
        }

        $jumpUrl = (string)($data['jump_url'] ?? $data['login_url'] ?? '');
        if ($jumpUrl === '') {
            $jumpUrl = '/api/client/templogin?token=' . urlencode($tempToken);
        }
        if (!preg_match('#^https?://#i', $jumpUrl)) {
            $baseUrl = idcserver_buildBaseUrl($params);
            if ($baseUrl === '') {
                return ['code' => 500, 'msg' => '服务器地址未配置'];
            }
            $jumpUrl = $baseUrl . '/' . ltrim($jumpUrl, '/');
        }

        return [
            'code' => 200,
            'msg'  => '临时凭据生成成功',
            'data' => [
                'temp_token' => $tempToken,
                'expire'     => $data['expire'] ?? ($data['expire_in'] ?? 0),
                'jump_url'   => $jumpUrl,
            ],
        ];
    }

    return [
        'code' => $res['code'] ?? 500,
        'msg'  => $res['msg'] ?? '获取临时凭据失败',
    ];
}

// 跳转到QuickIDC管理页面（客户端可调用函数）
function idcserver_openidc_manage($params)
{
    return idcserver_getTempToken($params);
}

// 创建虚拟机
function idcserver_generateVmUuid()
{
    try {
        return 'vm-' . bin2hex(random_bytes(8));
    } catch (Exception $e) {
        return 'vm-' . uniqid();
    }
}

function idcserver_generatePassword($length = 16)
{
    if (function_exists('randStr')) {
        try {
            $value = randStr($length);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        } catch (Exception $e) {
            // 回落到本地生成
        }
    }

    $chars = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#%^&*';
    $max   = strlen($chars) - 1;
    $value = '';
    for ($i = 0; $i < $length; $i++) {
        try {
            $index = random_int(0, $max);
        } catch (Exception $e) {
            $index = mt_rand(0, $max);
        }
        $value .= $chars[$index];
    }
    return $value;
}

// 等待异步任务结束；超时返回 timeout（不视为失败）
function idcserver_waitTask($params, $taskId, $timeout = 30)
{
    if ($taskId === '') {
        return null;
    }

    $deadline = time() + $timeout;
    while (time() < $deadline) {
        $res = idcserver_Curl($params, [
            'url'  => '/api/tasks/' . idcserver_path($taskId),
            'type' => 'application/x-www-form-urlencoded',
            'data' => [],
        ], 'GET');

        if (isset($res['code']) && $res['code'] == 200 && is_array($res['data'] ?? null)) {
            $task   = $res['data'];
            $status = (string)($task['status'] ?? '');
            if ($status === 'completed') {
                return ['status' => 'completed', 'msg' => (string)($task['message'] ?? '')];
            }
            if (in_array($status, ['failed', 'stopped', 'cancelled'], true)) {
                $msg = (string)($task['error_message'] ?? $task['error'] ?? $task['message'] ?? '任务执行失败');
                return ['status' => $status, 'msg' => $msg];
            }
        }

        usleep(1500000);
    }

    return ['status' => 'timeout', 'msg' => '任务仍在执行'];
}

// 轮询详情，直到虚拟机在 Go 主控中可见（创建任务是异步的）
function idcserver_waitVMDetail($params, $timeout = 15)
{
    $deadline = time() + $timeout;
    $last = null;
    while (time() < $deadline) {
        $last = idcserver_fetchDetail($params);
        if (isset($last['code']) && $last['code'] == 200) {
            return $last;
        }
        usleep(1200000);
    }
    return $last;
}

function idcserver_CreateAccount($params)
{
    idcserver_debug('开始创建虚拟机', ['domain' => $params['domain'] ?? null]);

    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);
    $generatedUuid = false;
    if ($vm_uuid === '' || strlen($vm_uuid) > 128 || !preg_match('/^[A-Za-z0-9._-]+$/', $vm_uuid)) {
        // 魔方财务的 domain 可能为空或包含 Go 主控不接受的字符
        $vm_uuid = idcserver_generateVmUuid();
        $generatedUuid = true;
    }
    // 本次调用内统一使用实际 vm_uuid（后续 IP 查询、数据库写回都依赖它）
    $params['domain'] = $vm_uuid;

    // 生成 UUID 时先落库，避免创建成功但后续写库失败导致重试再建一台
    if ($generatedUuid && class_exists('think\Db') && !empty($params['hostid'])) {
        try {
            Db::name('host')->where('id', $params['hostid'])->update(['domain' => $vm_uuid]);
        } catch (\Exception $e) {
            idcserver_debug('预写虚拟机标识失败', ['error' => $e->getMessage()]);
        }
    }

    $vc_port = mt_rand(10000, 59999);
    $vc_pass = trim((string)($params['password'] ?? ''));
    if ($vc_pass === '') {
        $vc_pass = idcserver_generatePassword(16);
    }

    // 内存/硬盘/带宽/流量均为纯数字 MB / Mbps
    $mem_num = (int)($params['configoptions']['memory'] ?? 1024);
    $hdd_num = (int)($params['configoptions']['disk'] ?? 8192);
    $speed_u = (int)($params['configoptions']['egress'] ?? 100);
    $speed_d = (int)($params['configoptions']['ingress'] ?? 100);
    $flu_num = (int)($params['configoptions']['traffic_limit'] ?? 102400);

    // 解析流量控制规则 flu_rst：格式 "天数,限速Mbps,上次重置时间戳"
    $flu_rst_str   = $params['configoptions']['flu_rst'] ?? '31,10,0';
    $flu_rst_parts = array_map('intval', explode(',', $flu_rst_str));
    $flu_rst = [
        $flu_rst_parts[0] ?? 31,
        $flu_rst_parts[1] ?? 10,
        !empty($flu_rst_parts[2]) && $flu_rst_parts[2] > 0 ? $flu_rst_parts[2] : time(),
    ];

    // 构建虚拟机配置（字段名与 Go 版 handleVMCreate 对齐）
    $vm_config = [
        'vm_uuid' => $vm_uuid,
        'vm_name' => $vm_uuid,
        'os_name' => $params['configoptions']['image'] ?? 'debian12',
        'os_pass' => $vc_pass,
        'vc_port' => $vc_port,
        'vc_pass' => $vc_pass,
        // 资源配置
        'cpu_num' => (int)($params['configoptions']['cpus'] ?? 1),
        'gpu_num' => (int)($params['configoptions']['gpu_mem'] ?? 0),
        'mem_num' => $mem_num,
        'hdd_num' => $hdd_num,
        // 网络配置
        'speed_u' => $speed_u,
        'speed_d' => $speed_d,
        'flu_num' => $flu_num,
        'flu_rst' => $flu_rst,
        // 配额（Go 版仅套餐模式生效，保留提交值便于主控扩展）
        'nat_num' => (int)($params['configoptions']['nat_limit'] ?? 5),
        'web_num' => (int)($params['configoptions']['proxy_limit'] ?? 1),
        'bak_num' => (int)($params['configoptions']['bak_num'] ?? 1),
        'iso_num' => (int)($params['configoptions']['iso_num'] ?? 1),
        'pci_num' => count(array_filter(array_map('trim', explode(',', $params['configoptions']['pci_ids'] ?? '')))),
        'usb_num' => count(array_filter(array_map('trim', explode(',', $params['configoptions']['usb_ids'] ?? '')))),
        'dat_num' => (int)($params['configoptions']['dat_num'] ?? 1),
        'dat_all' => (int)($params['configoptions']['dat_all'] ?? 0),
        // 默认 NAT 网卡：地址由主控的 IP 分配器自动补齐
        'nic_all' => [
            'eth0' => [
                'nic_type' => 'nat',
                'mac_addr' => generateRandomMac(),
                'ip4_addr' => '',
                'ip6_addr' => '',
            ],
        ],
    ];

    $planName = trim((string)($params['configoptions']['plan_name'] ?? ''));
    if ($planName !== '') {
        // 套餐模式下主控会以套餐规格/配额为准
        $vm_config['plan_name'] = $planName;
    }

    $res = idcserver_JSONCurl($params, [
        'url'  => '/api/client/create/' . idcserver_path($hs_name),
        'type' => 'application/json',
        'data' => $vm_config,
    ], 'POST');
    idcserver_debug('创建响应', $res);

    if (!isset($res['code']) || !in_array((int)$res['code'], [200, 409], true)) {
        return ['status' => 'error', 'msg' => $res['msg'] ?? '创建失败'];
    }

    $alreadyExists = (int)$res['code'] === 409;
    if (!$alreadyExists) {
        // Go 版创建是异步任务：先等任务结束，失败则明确返回失败
        $taskId = (string)($res['data']['task_id'] ?? '');
        if ($taskId !== '') {
            $taskResult = idcserver_waitTask($params, $taskId, 10);
            if ($taskResult !== null && !in_array($taskResult['status'], ['completed', 'timeout'], true)) {
                return ['status' => 'error', 'msg' => '创建失败: ' . $taskResult['msg']];
            }
        }
    } else {
        // 重复下单/重试：主控已有同 UUID 实例，按成功处理并同步信息
        idcserver_debug('虚拟机已存在，按成功处理', ['vm_uuid' => $vm_uuid]);
    }

    // 等待实例可查询（超时也继续写入已知信息，后续 Sync 会补齐 IP）
    $detail = idcserver_waitVMDetail($params, 6);

    $existingPassKnown = false;
    $existingPortKnown = false;
    if ($alreadyExists && isset($detail['data']['config']) && is_array($detail['data']['config'])) {
        $existingPass = trim((string)($detail['data']['config']['os_pass'] ?? ''));
        if ($existingPass !== '' && $existingPass !== '******') {
            $vc_pass = $existingPass;
            $existingPassKnown = true;
        }
        $existingPort = (string)($detail['data']['config']['vc_port'] ?? '');
        if ($existingPort !== '') {
            $vc_port = $existingPort;
            $existingPortKnown = true;
        }
    }

    $ipInfo = idcserver_getContainerIPs($params, $vm_uuid);

    $update = [
        'dedicatedip'  => $ipInfo['dedicatedip'],
        'assignedips'  => $ipInfo['assignedips'],
        'domainstatus' => 'Active',
        'username'     => 'root',
        'password'     => $vc_pass,
        'port'         => $vc_port,
    ];
    if ($generatedUuid) {
        $update['domain'] = $vm_uuid;
    }
    if ($alreadyExists && !$existingPassKnown) {
        // 查不到现有系统密码时不要覆盖，避免把可用密码改成随机值
        unset($update['password']);
    }
    if ($alreadyExists && !$existingPortKnown) {
        unset($update['port']);
    }

    try {
        Db::name('host')->where('id', $params['hostid'])->update($update);
    } catch (\Exception $e) {
        $prefix = $alreadyExists ? '虚拟机已存在' : '虚拟机已创建';
        return ['status' => 'error', 'msg' => $prefix . '，但同步数据到面板失败: ' . $e->getMessage()];
    }

    return [
        'status' => 'success',
        'msg'    => $alreadyExists ? '虚拟机已存在，信息已同步' : ($res['msg'] ?? '虚拟机创建成功'),
    ];
}

// 生成随机MAC地址
function generateRandomMac() {
    $mac = '';
    for ($i = 0; $i < 6; $i++) {
        $mac .= sprintf('%02x', mt_rand(0, 255));
        if ($i < 5) $mac .= ':';
    }
    return $mac;
}

// 解析大小字符串（支持MB/GB单位）
// 解析设备ID字符串，转换为pci_all/usb_all所需的字典格式（键为设备ID，值为空对象）
function idcserver_parseDeviceIds($ids_str) {
    if (empty(trim($ids_str))) {
        return [];
    }
    $result = [];
    $ids = array_filter(array_map('trim', explode(',', $ids_str)));
    foreach ($ids as $id) {
        if ($id !== '') {
            $result[$id] = [];  // 空对象，后端VFConfig/USBInfos会用默认值初始化
        }
    }
    return $result;
}

function idcserver_parseSize($size_str) {
    $size_str = trim(strtoupper($size_str));
    if (preg_match('/(\d+)\s*(MB|GB)?/', $size_str, $matches)) {
        $value = (int)$matches[1];
        $unit = $matches[2] ?? 'MB';
        if ($unit === 'GB') {
            return $value * 1024; // 转换为MB
        }
        return $value;
    }
    return (int)$size_str; // 默认当作MB
}

// 解析带宽字符串（支持Mbit/Gbit单位）
function idcserver_parseBandwidth($bandwidth_str) {
    $bandwidth_str = trim(strtoupper($bandwidth_str));
    if (preg_match('/(\d+)\s*(MBIT|GBIT)?/', $bandwidth_str, $matches)) {
        $value = (int)$matches[1];
        $unit = $matches[2] ?? 'MBIT';
        if ($unit === 'GBIT') {
            return $value * 1000; // 转换为Mbit
        }
        return $value;
    }
    return (int)$bandwidth_str; // 默认当作Mbit
}

// 同步虚拟机信息
function idcserver_Sync($params)
{
    $vm_uuid = idcserver_vmUuid($params);
    $res = idcserver_fetchDetail($params);

    if (isset($res['code']) && $res['code'] == 200) {
        if (class_exists('think\Db') && isset($params['hostid'])) {
            try {
                $ipInfo = idcserver_getContainerIPs($params, $vm_uuid);

                $update_data = [
                    'dedicatedip' => $ipInfo['dedicatedip'],
                    'assignedips' => $ipInfo['assignedips'],
                ];

                // 从虚拟机配置中获取 VNC 端口
                $vcPort = $res['data']['config']['vc_port'] ?? '';
                if ($vcPort !== '' && $vcPort !== null) {
                    $update_data['port'] = $vcPort;
                }
                if ($vm_uuid === '' || empty($params['domain'])) {
                    $update_data['domain'] = $res['data']['uuid'] ?? $vm_uuid;
                }

                Db::name('host')->where('id', $params['hostid'])->update($update_data);
            } catch (\Exception $e) {
                idcserver_debug('同步数据库失败', ['error' => $e->getMessage()]);
            }
        }
        return ['status' => 'success', 'msg' => $res['msg'] ?? '同步成功'];
    }

    return ['status' => 'error', 'msg' => $res['msg'] ?? '同步失败'];
}

// 删除虚拟机
function idcserver_TerminateAccount($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    if ($vm_uuid === '') {
        return ['status' => 'error', 'msg' => '虚拟机标识缺失'];
    }

    // Go 版管理员删除他人虚拟机时必须携带 confirm_owner（主所有者）
    $confirmOwner = '';
    $detail = idcserver_fetchDetail($params);
    if (isset($detail['code']) && $detail['code'] == 200) {
        $ownAll = $detail['data']['config']['own_all'] ?? [];
        if (is_array($ownAll)) {
            $virtualUser = $hs_name . '-' . $vm_uuid;
            $names = [];
            foreach (array_keys($ownAll) as $name) {
                $name = (string)$name;
                if ($name === '' || $name === 'admin' || $name === $virtualUser) {
                    continue;
                }
                $names[] = $name;
            }
            sort($names);
            $confirmOwner = $names[0] ?? '';
        }
    }

    $url = '/api/client/delete/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid);
    if ($confirmOwner !== '') {
        $url .= '?confirm_owner=' . urlencode($confirmOwner);
    }

    $res = idcserver_Curl($params, [
        'url'  => $url,
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'DELETE');

    return isset($res['code']) && $res['code'] == 200
        ? ['status' => 'success', 'msg' => $res['msg'] ?? '删除成功']
        : ['status' => 'error', 'msg' => $res['msg'] ?? '删除失败'];
}

// 启动虚拟机（Go 版 power 接口同时接受 S_START / start）
function idcserver_On($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $data = [
        'url'  => '/api/client/powers/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/json',
        'data' => ['action' => 'S_START'],
    ];
    $res = idcserver_JSONCurl($params, $data, 'POST');

    return isset($res['code']) && $res['code'] == 200
        ? ['status' => 'success', 'msg' => $res['msg'] ?? '开机成功']
        : ['status' => 'error', 'msg' => $res['msg'] ?? '开机失败'];
}

// 关闭虚拟机
function idcserver_Off($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $data = [
        'url'  => '/api/client/powers/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/json',
        'data' => ['action' => 'H_CLOSE'],
    ];
    $res = idcserver_JSONCurl($params, $data, 'POST');

    if (isset($res['code']) && $res['code'] == 200) {
        return ['status' => 'success', 'msg' => $res['msg'] ?? '关机成功'];
    } else {
        return ['status' => 'error', 'msg' => $res['msg'] ?? '关机失败'];
    }
}

// 暂停虚拟机
function idcserver_SuspendAccount($params)
{
    idcserver_debug('开始暂停虚拟机', ['domain' => $params['domain'] ?? null]);

    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $data = [
        'url'  => '/api/client/powers/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/json',
        'data' => ['action' => 'A_PAUSE'],
    ];
    $res = idcserver_JSONCurl($params, $data, 'POST');

    if (isset($res['code']) && $res['code'] == 200) {
        return ['status' => 'success', 'msg' => $res['msg'] ?? '虚拟机暂停成功'];
    } else {
        return ['status' => 'error', 'msg' => $res['msg'] ?? '虚拟机暂停失败'];
    }
}

// 恢复虚拟机：Go 版用 A_WAKED 唤醒，而不是重新启动
function idcserver_UnsuspendAccount($params)
{
    idcserver_debug('开始解除暂停虚拟机', ['domain' => $params['domain'] ?? null]);

    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $data = [
        'url'  => '/api/client/powers/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/json',
        'data' => ['action' => 'A_WAKED'],
    ];
    $res = idcserver_JSONCurl($params, $data, 'POST');

    if (isset($res['code']) && $res['code'] == 200) {
        return ['status' => 'success', 'msg' => $res['msg'] ?? '虚拟机恢复成功'];
    } else {
        return ['status' => 'error', 'msg' => $res['msg'] ?? '虚拟机恢复失败'];
    }
}

// 重启虚拟机
function idcserver_Reboot($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $data = [
        'url'  => '/api/client/powers/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/json',
        'data' => ['action' => 'S_RESET'],
    ];
    $res = idcserver_JSONCurl($params, $data, 'POST');

    if (isset($res['code']) && $res['code'] == 200) {
        return ['status' => 'success', 'msg' => $res['msg'] ?? '重启成功'];
    } else {
        return ['status' => 'error', 'msg' => $res['msg'] ?? '重启失败'];
    }
}

// 获取容器NAT规则数量（对齐Python的API端点）
function idcserver_rawNATList($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $res = idcserver_Curl($params, [
        'url'  => '/api/client/natget/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'GET');

    if (isset($res['code']) && $res['code'] == 200 && is_array($res['data'] ?? null)) {
        return $res['data'];
    }
    return null;
}

function idcserver_getNATRuleCount($params)
{
    $list = idcserver_rawNATList($params);
    return $list === null ? 0 : count($list);
}

// 添加 NAT 端口转发（Go 版 PortData：wan_port / lan_port / lan_addr / nat_tips）
// 模板支持端口段，这里拆成多条单端口规则逐条下发。
function idcserver_natadd($params)
{
    parse_str(file_get_contents("php://input"), $post);

    $lanStart = intval($post['sport'] ?? 0);
    $lanEnd   = intval($post['sport_end'] ?? 0);
    $wanStart = intval($post['dport'] ?? 0);
    $wanEnd   = intval($post['dport_end'] ?? 0);
    $portCount = intval($post['port_count'] ?? 1);
    $description = trim((string)($post['description'] ?? ''));

    if ($lanEnd < $lanStart) {
        $lanEnd = $lanStart;
    }
    if ($portCount > 1 && $lanEnd === $lanStart) {
        $lanEnd = $lanStart + $portCount - 1;
    }
    if ($wanStart > 0 && $wanEnd < $wanStart) {
        $wanEnd = $wanStart;
    }

    if ($lanStart <= 0 || $lanStart > 65535 || $lanEnd > 65535) {
        return ['status' => 'error', 'msg' => '内网端口超过范围'];
    }
    if ($wanStart > 0 && ($wanStart < 10000 || $wanEnd > 65535)) {
        return ['status' => 'error', 'msg' => '外网端口范围为10000-65535'];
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
        return ['status' => 'error', 'msg' => '单次最多添加50个端口'];
    }

    $nat_limit = intval($params['configoptions']['nat_limit'] ?? 5);
    $current_count = idcserver_getNATRuleCount($params);
    if ($current_count + $count > $nat_limit) {
        $remaining = max(0, $nat_limit - $current_count);
        return ['status' => 'error', 'msg' => "NAT规则配额不足（剩余 {$remaining} 条，本次需要 {$count} 条）"];
    }

    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);
    $added = 0;

    for ($i = 0; $i < $count; $i++) {
        $portData = [
            'lan_port' => $lanStart + $i,
            'wan_port' => $wanStart > 0 ? $wanStart + $i : 0,
            'lan_addr' => '',
            'nat_tips' => $description,
        ];

        $res = idcserver_JSONCurl($params, [
            'url'  => '/api/client/natadd/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
            'type' => 'application/json',
            'data' => $portData,
        ], 'POST');

        if (!isset($res['code']) || $res['code'] != 200) {
            $msg = $res['msg'] ?? 'NAT转发添加失败';
            if ($added > 0) {
                $msg .= "（已成功添加 {$added} 条，剩余未添加）";
            }
            return ['status' => 'error', 'msg' => $msg];
        }
        $added++;
    }

    return ['status' => 'success', 'msg' => "NAT转发添加成功（{$added}条）"];
}

// 删除 NAT 端口转发：优先按 rule_index，兼容模板按端口范围提交
function idcserver_natdel($params)
{
    parse_str(file_get_contents("php://input"), $post);

    $ruleIndex = intval($post['rule_index'] ?? -1);
    $indexes = [];

    if ($ruleIndex >= 0) {
        $indexes = [$ruleIndex];
    } else {
        $wanStart = intval($post['dport'] ?? 0);
        $wanEnd   = intval($post['dport_end'] ?? 0);
        $lanStart = intval($post['sport'] ?? 0);
        $lanEnd   = intval($post['sport_end'] ?? 0);
        if ($wanEnd < $wanStart) $wanEnd = $wanStart;
        if ($lanEnd < $lanStart) $lanEnd = $lanStart;

        $rawList = idcserver_rawNATList($params);
        if ($rawList === null) {
            return ['status' => 'error', 'msg' => '获取NAT规则失败'];
        }
        foreach ($rawList as $index => $rule) {
            $wan = (int)($rule['wan_port'] ?? 0);
            $lan = (int)($rule['lan_port'] ?? 0);
            if (($wanStart <= 0 || ($wan >= $wanStart && $wan <= $wanEnd))
                && ($lanStart <= 0 || ($lan >= $lanStart && $lan <= $lanEnd))) {
                $indexes[] = $index;
            }
        }
    }

    if (empty($indexes)) {
        return ['status' => 'error', 'msg' => '未找到匹配的NAT规则'];
    }

    // 从后往前删除，避免索引变化导致误删
    rsort($indexes);
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);
    $deleted = 0;
    $lastError = '';

    foreach ($indexes as $index) {
        $res = idcserver_Curl($params, [
            'url'  => '/api/client/natdel/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid) . '/' . intval($index),
            'type' => 'application/x-www-form-urlencoded',
            'data' => [],
        ], 'DELETE');

        if (isset($res['code']) && $res['code'] == 200) {
            $deleted++;
        } else {
            $lastError = $res['msg'] ?? 'NAT转发删除失败';
        }
    }

    if ($deleted === 0) {
        return ['status' => 'error', 'msg' => $lastError !== '' ? $lastError : 'NAT转发删除失败'];
    }

    return [
        'status' => 'success',
        'msg'    => $lastError === '' ? "NAT转发删除成功（{$deleted}条）" : "已删除 {$deleted} 条，部分失败: {$lastError}",
    ];
}

// 查询虚拟机运行状态（对齐Python的API端点）
function idcserver_Status($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $res = idcserver_Curl($params, [
        'url'  => '/api/client/status/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'GET');

    if (isset($res['code']) && $res['code'] == 200) {
        $result = ['status' => 'success'];

        // Go 版返回 data.power_status（VMPowers 枚举）
        $data = $res['data'] ?? [];
        $vmStatus = '';
        if (isset($data['power_status'])) {
            $vmStatus = $data['power_status'];
        } elseif (isset($data[0]['vm_status'])) {
            $vmStatus = $data[0]['vm_status'];
        }

        switch (strtoupper((string)$vmStatus)) {
            case 'STARTED':
            case 'RUNNING':
                $result['data']['status'] = 'on';
                $result['data']['des'] = '运行中';
                break;
            case 'STOPPED':
            case 'SHUTDOWN':
                $result['data']['status'] = 'off';
                $result['data']['des'] = '已关机';
                break;
            case 'ON_STOP':
                $result['data']['status'] = 'off';
                $result['data']['des'] = '关机中';
                break;
            case 'ON_SAVE':
                $result['data']['status'] = 'suspend';
                $result['data']['des'] = '暂停中';
                break;
            case 'ON_WAKE':
                $result['data']['status'] = 'on';
                $result['data']['des'] = '唤醒中';
                break;
            case 'SUSPEND':
            case 'FROZEN':
            case 'SUSPENDED':
            case 'PAUSED':
                $result['data']['status'] = 'suspend';
                $result['data']['des'] = '已暂停';
                break;
            default:
                $result['data']['status'] = 'unknown';
                $result['data']['des'] = '无法获取状态';
                break;
        }

        return $result;
    }

    return ['status' => 'error', 'msg' => $res['msg'] ?? '获取状态失败'];
}

// 重置容器密码
function idcserver_CrackPassword($params, $new_pass)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    if (trim((string)$new_pass) === '') {
        return ['status' => 'error', 'msg' => '新密码不能为空'];
    }

    $res = idcserver_JSONCurl($params, [
        'url'  => '/api/client/password/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/json',
        'data' => [
            'type'     => 'os_password',
            'password' => $new_pass,
        ],
    ], 'POST');

    if (isset($res['code']) && $res['code'] == 200) {
        try {
            Db::name('host')->where('id', $params['hostid'])->update(['password' => $new_pass]);
        } catch (\Exception $e) {
            return ['status' => 'error', 'msg' => '密码重置成功，但同步新密码到面板数据库失败: ' . $e->getMessage()];
        }
        return ['status' => 'success', 'msg' => $res['msg'] ?? '密码重置成功'];
    }

    return ['status' => 'error', 'msg' => $res['msg'] ?? '密码重置失败'];
}

// 重装容器操作系统
//
// Go 版把重装拆成独立接口 POST /api/client/reinstall/:hs/:vm，
// 且该接口不接受系统名/密码（直接使用虚拟机当前配置），因此需要：
//   1) 镜像变化时先 PUT /api/client/update 更新 os_name；
//   2) 有新密码时先 POST /api/client/password 更新 os_pass；
//   3) 再提交重装任务。
function idcserver_Reinstall($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);
    $reinstall_pass = trim((string)($params['password'] ?? ''));
    $os_name = trim((string)($params['configoptions']['image'] ?? ''));

    if ($vm_uuid === '') {
        return ['status' => 'error', 'msg' => '虚拟机标识缺失'];
    }

    $detail = idcserver_fetchDetail($params);
    $currentOs = '';
    if (isset($detail['code']) && $detail['code'] == 200) {
        $currentOs = (string)($detail['data']['config']['os_name'] ?? '');
    }

    if ($os_name !== '' && $currentOs !== '' && $os_name !== $currentOs) {
        $updateRes = idcserver_JSONCurl($params, [
            'url'  => '/api/client/update/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
            'type' => 'application/json',
            'data' => ['os_name' => $os_name],
        ], 'PUT');

        if (!isset($updateRes['code']) || $updateRes['code'] != 200) {
            return ['status' => 'error', 'msg' => $updateRes['msg'] ?? '更新操作系统失败'];
        }
        $updateTask = (string)($updateRes['data']['task_id'] ?? '');
        if ($updateTask !== '') {
            $taskResult = idcserver_waitTask($params, $updateTask, 30);
            if ($taskResult !== null && $taskResult['status'] === 'timeout') {
                // 更新任务尚未结束就提交重装会与改配任务并发，先让调用方稍后重试
                return ['status' => 'error', 'msg' => '操作系统更新任务仍在执行，请稍后重试'];
            }
            if ($taskResult !== null && !in_array($taskResult['status'], ['completed'], true)) {
                return ['status' => 'error', 'msg' => '更新操作系统失败: ' . $taskResult['msg']];
            }
        }
    }

    if ($reinstall_pass !== '') {
        $pwdRes = idcserver_JSONCurl($params, [
            'url'  => '/api/client/password/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
            'type' => 'application/json',
            'data' => ['type' => 'os_password', 'password' => $reinstall_pass],
        ], 'POST');
        if (!isset($pwdRes['code']) || $pwdRes['code'] != 200) {
            return ['status' => 'error', 'msg' => $pwdRes['msg'] ?? '设置重装密码失败'];
        }
    }

    $res = idcserver_JSONCurl($params, [
        'url'  => '/api/client/reinstall/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/json',
        'data' => [],
    ], 'POST');

    if (!isset($res['code']) || $res['code'] != 200) {
        return ['status' => 'error', 'msg' => $res['msg'] ?? '重装失败'];
    }

    $taskId = (string)($res['data']['task_id'] ?? '');
    if ($taskId !== '') {
        $taskResult = idcserver_waitTask($params, $taskId, 10);
        if ($taskResult !== null && !in_array($taskResult['status'], ['completed', 'timeout'], true)) {
            return ['status' => 'error', 'msg' => '重装失败: ' . $taskResult['msg']];
        }
    }

    return ['status' => 'success', 'msg' => $res['msg'] ?? '系统重装任务已提交'];
}

// 发送 JSON 请求（写请求自动携带 CSRF）
function idcserver_JSONCurl($params, $data = [], $request = 'POST')
{
    $request = strtoupper($request);
    $path    = (string)($data['url'] ?? '');

    $payload = null;
    if (array_key_exists('data', $data) && $data['data'] !== null) {
        $payload = json_encode($data['data']);
    } elseif (in_array($request, ['POST', 'PUT'], true)) {
        $payload = '{}';
    }

    return idcserver_http($params, $request, $path, $payload, 'application/json');
}

// 发送通用请求（GET 参数自动拼接，POST/PUT 兼容表单与 JSON）
function idcserver_Curl($params, $data = [], $request = 'POST')
{
    $request     = strtoupper($request);
    $path        = (string)($data['url'] ?? '');
    $body        = $data['data'] ?? null;
    $contentType = (string)($data['type'] ?? 'application/x-www-form-urlencoded');

    if ($request === 'GET') {
        if (!empty($body)) {
            if (is_array($body)) {
                $path .= (strpos($path, '?') === false ? '?' : '&') . http_build_query($body);
            } elseif (is_string($body)) {
                $path .= (strpos($path, '?') === false ? '?' : '&') . $body;
            }
        }
        return idcserver_http($params, 'GET', $path, null, $contentType);
    }

    $payload = null;
    if (is_array($body)) {
        $payload = stripos($contentType, 'json') !== false ? json_encode($body) : http_build_query($body);
    } elseif (is_string($body)) {
        $payload = $body;
    } elseif (in_array($request, ['POST', 'PUT'], true)) {
        $payload = stripos($contentType, 'json') !== false ? '{}' : '';
    }

    return idcserver_http($params, $request, $path, $payload, $contentType);
}

// 转换API响应以适配前端模板（Go 版详情/列表结构与 Python 版不同）
function idcserver_TransformAPIResponse($action, $response)
{
    if (!is_array($response)) {
        return ['code' => 500, 'msg' => '服务器返回了无效的响应格式'];
    }
    if (isset($response['error']) && !isset($response['msg'])) {
        $response['msg'] = $response['error'];
    }
    if (!isset($response['code']) || $response['code'] != 200) {
        return $response;
    }

    $data = $response['data'] ?? [];

    switch ($action) {
        case 'getinfo':
            return $response;

        case 'getstats':
        case 'getinfoall':
            return idcserver_buildInfoResponse($response);

        case 'gettraffic':
            $status = is_array($data) && isset($data['status'][0]) && is_array($data['status'][0])
                ? $data['status'][0] : [];
            $usedMb = (int)($status['flu_usage'] ?? 0);
            return [
                'code' => 200,
                'msg'  => '获取流量使用量成功',
                'data' => [
                    'used'    => $usedMb * 1024 * 1024,
                    'used_mb' => $usedMb,
                ],
            ];

        case 'ipv4list':
            $list = idcserver_mapIPv4List($data);
            return [
                'code' => 200,
                'msg'  => $response['msg'] ?? 'IPv4列表获取成功',
                'data' => [
                    'list'    => $list,
                    'limit'   => 0,
                    'current' => count($list),
                ],
            ];

        case 'ipv6list':
            $list = idcserver_mapIPv6List($data);
            return [
                'code' => 200,
                'msg'  => $response['msg'] ?? 'IPv6列表获取成功',
                'data' => [
                    'list'    => $list,
                    'limit'   => 0,
                    'current' => count($list),
                ],
            ];

        case 'natlist':
            $raw  = is_array($data) ? $data : [];
            $list = idcserver_mapNATList($raw);
            return [
                'code' => 200,
                'msg'  => $response['msg'] ?? 'NAT列表获取成功',
                'data' => [
                    'list'    => $list,
                    'limit'   => 0,
                    'current' => count($raw),
                ],
            ];

        case 'proxylist':
            $list = idcserver_mapProxyList($data);
            return [
                'code' => 200,
                'msg'  => $response['msg'] ?? 'Proxy列表获取成功',
                'data' => [
                    'list'    => $list,
                    'limit'   => 0,
                    'current' => count($list),
                ],
            ];
    }

    return $response;
}

// 把 Go 版 detail（{uuid, config, status}）映射成信息页需要的扁平结构
function idcserver_buildInfoResponse($response)
{
    $container = is_array($response['data'] ?? null) ? $response['data'] : [];
    $config    = is_array($container['config'] ?? null) ? $container['config'] : [];
    $status    = (isset($container['status'][0]) && is_array($container['status'][0]))
        ? $container['status'][0] : [];

    $cpuCores = (int)($config['cpu_num'] ?? 0);
    if ($cpuCores <= 0) {
        $cpuCores = (int)($status['cpu_total'] ?? 1);
    }

    $memTotal = (int)($config['mem_num'] ?? 0);
    if ($memTotal <= 0) {
        $memTotal = (int)($status['mem_total'] ?? 0);
    }

    $hddTotal = (int)($config['hdd_num'] ?? 0);
    if ($hddTotal <= 0) {
        $hddTotal = (int)($status['hdd_total'] ?? 0);
    }

    $fluTotal = (int)($config['flu_num'] ?? 0);
    if ($fluTotal <= 0) {
        $fluTotal = (int)($status['flu_total'] ?? 0);
    }

    $cpuUsage = (float)($status['cpu_usage'] ?? 0);
    $memUsed  = (int)($status['mem_usage'] ?? 0);
    $hddUsed  = (int)($status['hdd_usage'] ?? 0);
    $fluUsed  = (int)($status['flu_usage'] ?? 0);

    $ipv4 = '';
    $ipv6 = '';
    $nicAll = $config['nic_all'] ?? [];
    if (is_array($nicAll)) {
        foreach ($nicAll as $nic) {
            if (!is_array($nic)) {
                continue;
            }
            if ($ipv4 === '' && !empty($nic['ip4_addr'])) {
                $ipv4 = (string)$nic['ip4_addr'];
            }
            if ($ipv6 === '' && !empty($nic['ip6_addr'])) {
                $ipv6 = (string)$nic['ip6_addr'];
            }
        }
    }

    $powerStatus = (string)($status['vm_state'] ?? $status['ac_status'] ?? '');
    $onUpdate    = (int)($status['on_update'] ?? 0);

    return [
        'code' => 200,
        'msg'  => $response['msg'] ?? '获取容器信息成功',
        'data' => [
            'hostname'   => (string)($config['vm_uuid'] ?? $container['uuid'] ?? ''),
            'status'     => $powerStatus,
            'ipv4'       => $ipv4,
            'ipv6'       => $ipv6,
            'type'       => (string)($config['os_name'] ?? ''),
            'created_at' => '',
            'config'     => [
                'cpus'          => $cpuCores,
                'memory'        => idcserver_formatMB($memTotal),
                'disk'          => idcserver_formatMB($hddTotal),
                // 信息页按 GB 计算流量占比
                'traffic_limit' => $fluTotal > 0 ? round($fluTotal / 1024, 2) : 0,
            ],
            'cpu_usage'         => $cpuUsage,
            'memory_usage'      => idcserver_formatMB($memUsed),
            'memory_usage_raw'  => $memUsed * 1024 * 1024,
            'disk_usage'        => idcserver_formatMB($hddUsed),
            'disk_usage_raw'    => $hddUsed * 1024 * 1024,
            'traffic_usage'     => idcserver_formatMB($fluUsed),
            'traffic_usage_raw' => $fluUsed * 1024 * 1024,
            'cpu_percent'       => $cpuUsage,
            'memory_percent'    => idcserver_percent($memUsed, $memTotal),
            'disk_percent'      => idcserver_percent($hddUsed, $hddTotal),
            'last_update'       => $onUpdate > 0 ? date('Y-m-d H:i:s', $onUpdate) : date('Y-m-d H:i:s'),
            'timestamp'         => time(),
        ],
    ];
}

// 获取NAT规则列表（对齐Python的API端点）
function idcserver_natlist($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $res = idcserver_Curl($params, [
        'url'  => '/api/client/natget/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'GET');

    if ($res === null) {
        return ['code' => 500, 'msg' => '连接API服务器失败', 'data' => []];
    }
    return $res;
}

// 外网端口占用检测（Go 版没有 /api/nat/check，直接在插件侧按现有规则判断）
function idcserver_natcheck($params)
{
    $dport = intval($_GET['dport'] ?? ($_POST['dport'] ?? 0));
    $dtype = strtolower(trim((string)($_GET['dtype'] ?? ($_POST['dtype'] ?? 'tcp'))));

    if ($dport <= 0) {
        return ['code' => 400, 'msg' => '缺少端口参数', 'data' => ['available' => false, 'reason' => '缺少端口参数']];
    }
    if (!in_array($dtype, ['tcp', 'udp', 'both'], true)) {
        return ['code' => 400, 'msg' => '协议类型错误', 'data' => ['available' => false, 'reason' => '协议类型错误']];
    }
    if ($dport < 10000 || $dport > 65535) {
        return ['code' => 400, 'msg' => '端口范围为10000-65535', 'data' => ['available' => false, 'reason' => '端口范围为10000-65535']];
    }

    $list = idcserver_rawNATList($params);
    if (!is_array($list)) {
        return ['code' => 500, 'msg' => '连接服务器失败', 'data' => ['available' => false, 'reason' => '连接服务器失败']];
    }

    foreach ($list as $rule) {
        if ((int)($rule['wan_port'] ?? 0) === $dport) {
            return [
                'code' => 200,
                'msg'  => '端口已被占用',
                'data' => ['available' => false, 'reason' => '该外网端口已被其它转发规则占用'],
            ];
        }
    }

    return [
        'code' => 200,
        'msg'  => '端口可用',
        'data' => ['available' => true, 'reason' => ''],
    ];
}

// 获取VNC控制台URL（对齐Python的API端点）
function idcserver_vnc($params) {
    idcserver_debug('VNC控制台请求', ['domain' => $params['domain'] ?? null]);

    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    // 检查虚拟机状态
    $statusRes = idcserver_Curl($params, [
        'url'  => '/api/client/status/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'GET');

    if (!isset($statusRes['code']) || $statusRes['code'] != 200) {
        return ['status' => 'error', 'msg' => $statusRes['msg'] ?? '无法获取虚拟机状态'];
    }

    // 检查虚拟机是否运行
    $statusData = $statusRes['data'] ?? [];
    $vmStatus = '';
    if (isset($statusData['power_status'])) {
        $vmStatus = strtoupper((string)$statusData['power_status']);
    } elseif (isset($statusData[0]['vm_status'])) {
        $vmStatus = strtoupper((string)$statusData[0]['vm_status']);
    }
    if (!in_array($vmStatus, ['RUNNING', 'STARTED', 'ON_WAKE'], true)) {
        return ['status' => 'error', 'msg' => '虚拟机未运行，无法连接控制台'];
    }

    // 获取控制台访问地址（Go 版返回 console_url）
    $remoteRes = idcserver_Curl($params, [
        'url'  => '/api/client/remote/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'GET');

    if (!isset($remoteRes['code']) || $remoteRes['code'] != 200) {
        return ['status' => 'error', 'msg' => $remoteRes['msg'] ?? '生成控制台访问地址失败'];
    }

    $remoteData = is_array($remoteRes['data'] ?? null) ? $remoteRes['data'] : [];
    $consoleUrl = (string)($remoteData['console_url'] ?? $remoteData['url'] ?? $remoteData['novnc_url'] ?? '');
    if ($consoleUrl === '') {
        $reason = (string)($remoteData['console_error'] ?? '');
        return ['status' => 'error', 'msg' => $reason !== '' ? $reason : '控制台访问地址为空'];
    }
    if (!preg_match('#^https?://#i', $consoleUrl)) {
        $baseUrl = idcserver_buildBaseUrl($params);
        if ($baseUrl !== '') {
            $consoleUrl = $baseUrl . '/' . ltrim($consoleUrl, '/');
        }
    }

    return [
        'status' => 'success',
        'url'    => $consoleUrl,
        'msg'    => '控制台连接已准备就绪',
    ];
}

// 后台自定义按钮定义
function idcserver_AdminButton($params)
{
    if (!empty($params['domain'])) {
        return [
            'TrafficReset'   => '流量重置',
            'QuickIDCManage'  => 'QuickIDC管理',
        ];
    }
    return [];
}

// 后台跳转到QuickIDC管理页面
function idcserver_QuickIDCManage($params)
{
    idcserver_debug('后台QuickIDC管理跳转', ['domain' => $params['domain'] ?? null]);

    if (empty($params['domain'])) {
        return ['status' => 'error', 'msg' => '容器域名参数缺失'];
    }

    $result = idcserver_getTempToken($params);

    if (isset($result['code']) && $result['code'] == 200 && isset($result['data']['jump_url'])) {
        // 后台按钮通常不能直接跳转，返回URL供前端处理
        return [
            'status' => 'success',
            'msg'    => '临时凭据生成成功，请访问以下链接（5分钟内有效）：' . $result['data']['jump_url'],
        ];
    }

    return [
        'status' => 'error',
        'msg'    => $result['msg'] ?? '获取临时凭据失败',
    ];
}

// 处理流量重置请求
function idcserver_TrafficReset($params)
{
    idcserver_debug('流量重置请求', ['domain' => $params['domain'] ?? null]);

    $vm_uuid = idcserver_vmUuid($params);
    if ($vm_uuid === '') {
        return ['status' => 'error', 'msg' => '容器域名参数缺失'];
    }

    $hs_name = idcserver_hostName($params);

    // Go 版没有 flu_used 字段，流量周期以上次重置时间戳 flu_last_rst 为准
    $res = idcserver_JSONCurl($params, [
        'url'  => '/api/client/update/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/json',
        'data' => ['flu_last_rst' => time()],
    ], 'PUT');

    if (isset($res['code']) && $res['code'] == 200) {
        return ['status' => 'success', 'msg' => $res['msg'] ?? '流量计费周期已重置'];
    }

    return ['status' => 'error', 'msg' => $res['msg'] ?? '流量重置失败'];
}

// 获取IPv6绑定数量（对齐Python的API端点）
function idcserver_rawNicAll($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $res = idcserver_Curl($params, [
        'url'  => '/api/client/ipaddr/detail/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'GET');

    if (isset($res['code']) && $res['code'] == 200 && is_array($res['data'] ?? null)) {
        return $res['data'];
    }
    return null;
}

function idcserver_getIPv6BindingCount($params)
{
    $nicAll = idcserver_rawNicAll($params);
    if ($nicAll === null) {
        return 0;
    }
    return count(idcserver_mapIPv6List($nicAll));
}

// 添加公网 IPv4（Go 版 /public_ips：从公网池自动分配并下发 1:1 NAT）
function idcserver_ipv4add($params)
{
    parse_str(file_get_contents("php://input"), $post);
    $description = trim((string)($post['description'] ?? ''));

    $ipv4_limit = intval($params['configoptions']['ipv4_limit'] ?? 1);
    $current_count = idcserver_getIPv4BindingCount($params);
    if ($current_count >= $ipv4_limit) {
        return ['status' => 'error', 'msg' => "IPv4绑定数量已达到限制（{$ipv4_limit}个），无法添加更多绑定"];
    }

    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $res = idcserver_JSONCurl($params, [
        'url'  => '/api/hosts/' . idcserver_path($hs_name) . '/vms/' . idcserver_path($vm_uuid) . '/public_ips',
        'type' => 'application/json',
        'data' => ['comment' => $description],
    ], 'POST');

    if (isset($res['code']) && $res['code'] == 200) {
        $bind = $res['data'] ?? [];
        $addr = is_array($bind) ? (string)($bind['public_addr'] ?? '') : '';
        return [
            'status' => 'success',
            'msg'    => $addr !== '' ? "公网IPv4分配成功: {$addr}" : ($res['msg'] ?? 'IPv4绑定添加成功'),
        ];
    }

    return ['status' => 'error', 'msg' => $res['msg'] ?? 'IPv4绑定添加失败'];
}

// 删除公网 IPv4（模板提交 public_ipv4，Go 版按地址删除）
function idcserver_ipv4del($params)
{
    parse_str(file_get_contents("php://input"), $post);

    $addr = trim((string)($post['public_ipv4'] ?? $post['public_addr'] ?? ''));
    if ($addr === '') {
        return ['status' => 'error', 'msg' => '缺少公网IPv4地址'];
    }

    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $res = idcserver_Curl($params, [
        'url'  => '/api/hosts/' . idcserver_path($hs_name) . '/vms/' . idcserver_path($vm_uuid) . '/public_ips/' . idcserver_path($addr),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'DELETE');

    if (isset($res['code']) && $res['code'] == 200) {
        return ['status' => 'success', 'msg' => $res['msg'] ?? 'IPv4绑定删除成功'];
    }

    return ['status' => 'error', 'msg' => $res['msg'] ?? 'IPv4绑定删除失败'];
}

// 获取公网 IPv4 绑定列表
function idcserver_ipv4list($params)
{
    $res = idcserver_publicIPList($params);
    if (isset($res['code']) && $res['code'] == 200) {
        $ipv4_limit = intval($params['configoptions']['ipv4_limit'] ?? 1);
        $list = idcserver_mapIPv4List($res['data'] ?? []);

        return [
            'status' => 'success',
            'code'   => 200,
            'msg'    => $res['msg'] ?? 'IPv4绑定列表获取成功',
            'data'   => [
                'list'    => $list,
                'limit'   => $ipv4_limit,
                'current' => count($list),
            ],
        ];
    }

    return ['status' => 'error', 'msg' => $res['msg'] ?? 'IPv4绑定列表获取失败'];
}

function idcserver_getIPv4BindingCount($params)
{
    $res = idcserver_publicIPList($params);
    if (isset($res['code']) && $res['code'] == 200) {
        return count(idcserver_mapIPv4List($res['data'] ?? []));
    }
    return 0;
}

// 添加独立 IPv6：Go 版通过新增 nic_type=pub 的网卡从公网 IPv6 池分配
function idcserver_ipv6add($params)
{
    parse_str(file_get_contents("php://input"), $post);
    $description = trim((string)($post['description'] ?? ''));

    $ipv6_limit = intval($params['configoptions']['ipv6_limit'] ?? 1);
    $current_count = idcserver_getIPv6BindingCount($params);
    if ($current_count >= $ipv6_limit) {
        return ['status' => 'error', 'msg' => "IPv6绑定数量已达到限制（{$ipv6_limit}个），无法添加更多绑定"];
    }

    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $nicData = [
        'nic_type' => 'pub',
        'mac_addr' => '',
        'ip4_addr' => '',
        'ip6_addr' => '', // 由主控从公网 IPv6 池自动分配
        'nic_tips' => $description,
    ];

    $res = idcserver_JSONCurl($params, [
        'url'  => '/api/client/ipaddr/create/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/json',
        'data' => $nicData,
    ], 'POST');

    if (isset($res['code']) && $res['code'] == 200) {
        // Go 版在主机未配置 IPv6 池时可能只加网卡不分配地址，这里复核一次
        $nicAll = idcserver_rawNicAll($params);
        if ($nicAll !== null) {
            $list = idcserver_mapIPv6List($nicAll);
            if (count($list) <= $current_count) {
                return ['status' => 'error', 'msg' => '主控未分配 IPv6 地址，请检查主机公网 IPv6 地址池配置'];
            }
            $last = end($list);
            if (is_array($last) && !empty($last['public_ipv6'])) {
                return ['status' => 'success', 'msg' => 'IPv6绑定添加成功: ' . $last['public_ipv6']];
            }
        }
        return ['status' => 'success', 'msg' => $res['msg'] ?? 'IPv6绑定添加成功'];
    }

    return ['status' => 'error', 'msg' => $res['msg'] ?? 'IPv6绑定添加失败'];
}

// 删除独立 IPv6：按 IPv6 地址找到对应网卡，再按网卡名删除
function idcserver_ipv6del($params)
{
    parse_str(file_get_contents("php://input"), $post);

    $nicName = trim((string)($post['nic_name'] ?? $post['nic_index'] ?? ''));
    $address = trim((string)($post['public_ipv6'] ?? ''));

    if ($nicName === '' && $address === '') {
        return ['status' => 'error', 'msg' => '缺少IPv6地址或网卡名称'];
    }

    if ($nicName === '' && $address !== '') {
        $nicAll = idcserver_rawNicAll($params);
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
        return ['status' => 'error', 'msg' => '未找到对应的IPv6网卡'];
    }

    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $res = idcserver_Curl($params, [
        'url'  => '/api/client/ipaddr/delete/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid) . '/' . idcserver_path($nicName),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'DELETE');

    if (isset($res['code']) && $res['code'] == 200) {
        return ['status' => 'success', 'msg' => $res['msg'] ?? 'IPv6绑定删除成功'];
    }

    return ['status' => 'error', 'msg' => $res['msg'] ?? 'IPv6绑定删除失败'];
}

// 获取独立 IPv6 绑定列表
function idcserver_ipv6list($params)
{
    $nicAll = idcserver_rawNicAll($params);
    if ($nicAll === null) {
        return ['status' => 'error', 'data' => [], 'msg' => '获取IPv6绑定列表失败'];
    }

    $list = idcserver_mapIPv6List($nicAll);
    $ipv6_limit = intval($params['configoptions']['ipv6_limit'] ?? 1);

    return [
        'status' => 'success',
        'code'   => 200,
        'msg'    => 'IPv6绑定列表获取成功',
        'data'   => [
            'list'    => $list,
            'limit'   => $ipv6_limit,
            'current' => count($list),
        ],
    ];
}

// 解析反向代理目标地址（支持 host:port、http(s)://host:port、[IPv6]:port）
function idcserver_parseProxyTarget($target)
{
    $target = trim((string)$target);
    $scheme = 'http';
    if (preg_match('#^(https?)://#i', $target, $m)) {
        $scheme = strtolower($m[1]);
        $target = substr($target, strlen($m[0]));
    }
    $target = preg_replace('#/.*$#', '', $target);

    $host = $target;
    $port = $scheme === 'https' ? 443 : 80;

    if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $target, $m)) {
        $host = $m[1];
        if (!empty($m[2])) {
            $port = (int)$m[2];
        }
    } elseif (substr_count($target, ':') === 1) {
        list($host, $portText) = explode(':', $target, 2);
        $port = (int)$portText;
    }

    if ($port <= 0 || $port > 65535) {
        return ['', $scheme === 'https' ? 443 : 80, $scheme];
    }

    return [trim($host), $port, $scheme];
}

function idcserver_proxyIsHttps($post)
{
    $sslEnabled = strtolower(trim((string)($post['ssl_enabled'] ?? '')));
    $enableSsl  = strtolower(trim((string)($post['enable_ssl'] ?? '')));
    return in_array($sslEnabled, ['true', '1', 'on', 'yes'], true)
        || in_array($enableSsl, ['true', '1', 'on', 'yes'], true);
}

function idcserver_rawProxyList($params)
{
    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $res = idcserver_Curl($params, [
        'url'  => '/api/client/proxys/detail/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'GET');

    if (isset($res['code']) && $res['code'] == 200 && is_array($res['data'] ?? null)) {
        return $res['data'];
    }
    return null;
}

// 添加反向代理（Go 版 /proxys/create 接收 domain/backend_ip/backend_port/ssl_enabled）
function idcserver_proxyadd($params)
{
    parse_str(file_get_contents("php://input"), $post);

    $domain = trim((string)($post['domain'] ?? ''));
    $description = trim((string)($post['description'] ?? ''));
    $isHttps = idcserver_proxyIsHttps($post);

    if ($domain === '') {
        return ['status' => 'error', 'msg' => '请输入域名'];
    }
    if (!preg_match('/^([a-zA-Z0-9]([a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}$/', $domain)) {
        return ['status' => 'error', 'msg' => '域名格式无效'];
    }

    $proxy_limit = intval($params['configoptions']['proxy_limit'] ?? 1);
    if (idcserver_getProxyCount($params) >= $proxy_limit) {
        return ['status' => 'error', 'msg' => "已达到反向代理数量上限（{$proxy_limit}个），无法继续添加"];
    }

    list($backendHost, $backendPort, $scheme) = idcserver_parseProxyTarget($post['target'] ?? '');
    if ($scheme === 'https') {
        $isHttps = true;
    }
    if ($backendHost === '' || in_array(strtolower($backendHost), ['localhost', '127.0.0.1', '::1'], true)) {
        // 模板默认填 127.0.0.1，实际代理运行在主控侧，应指向虚拟机主 IPv4
        $primary = idcserver_primaryIPv4($params);
        if ($primary !== '') {
            $backendHost = $primary;
        }
    }
    if ($backendHost === '') {
        return ['status' => 'error', 'msg' => '无法确定后端地址，请填写目标地址'];
    }

    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $res = idcserver_JSONCurl($params, [
        'url'  => '/api/client/proxys/create/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid),
        'type' => 'application/json',
        'data' => [
            'domain'       => $domain,
            'backend_ip'   => $backendHost,
            'backend_port' => $backendPort,
            'ssl_enabled'  => $isHttps,
            'description'  => $description,
        ],
    ], 'POST');

    if (isset($res['code']) && $res['code'] == 200) {
        return ['status' => 'success', 'msg' => $res['msg'] ?? '反向代理添加成功'];
    }

    return ['status' => 'error', 'msg' => $res['msg'] ?? '添加反向代理失败'];
}

// 编辑反向代理（模板的 proxyedit 动作）
function idcserver_proxyedit($params)
{
    parse_str(file_get_contents("php://input"), $post);

    $domain = trim((string)($post['domain'] ?? ''));
    if ($domain === '') {
        return ['status' => 'error', 'msg' => '请输入域名'];
    }

    $list = idcserver_rawProxyList($params);
    if ($list === null) {
        return ['status' => 'error', 'msg' => '获取反向代理列表失败'];
    }

    $targetIndex = -1;
    if (isset($post['proxy_id']) && $post['proxy_id'] !== '') {
        $targetIndex = intval($post['proxy_id']);
    } elseif (isset($post['proxy_index']) && $post['proxy_index'] !== '') {
        $targetIndex = intval($post['proxy_index']);
    }
    $index = -1;
    if ($targetIndex >= 0 && isset($list[$targetIndex])) {
        $index = $targetIndex;
    } else {
        foreach ($list as $i => $item) {
            $existing = (string)($item['domain'] ?? $item['web_addr'] ?? '');
            if ($existing === $domain) {
                $index = $i;
                break;
            }
        }
    }

    if ($index < 0) {
        return ['status' => 'error', 'msg' => '未找到要编辑的反向代理'];
    }

    $description = trim((string)($post['description'] ?? ''));
    $isHttps = idcserver_proxyIsHttps($post);
    list($backendHost, $backendPort, $scheme) = idcserver_parseProxyTarget($post['target'] ?? '');
    if ($scheme === 'https') {
        $isHttps = true;
    }
    if ($backendHost === '' || in_array(strtolower($backendHost), ['localhost', '127.0.0.1', '::1'], true)) {
        $primary = idcserver_primaryIPv4($params);
        if ($primary !== '') {
            $backendHost = $primary;
        }
    }

    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $res = idcserver_JSONCurl($params, [
        'url'  => '/api/client/proxys/update/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid) . '/' . intval($index),
        'type' => 'application/json',
        'data' => [
            'domain'       => $domain,
            'backend_ip'   => $backendHost,
            'backend_port' => $backendPort,
            'ssl_enabled'  => $isHttps,
            'description'  => $description,
        ],
    ], 'PUT');

    if (isset($res['code']) && $res['code'] == 200) {
        return ['status' => 'success', 'msg' => $res['msg'] ?? '反向代理更新成功'];
    }

    return ['status' => 'error', 'msg' => $res['msg'] ?? '更新反向代理失败'];
}

// 删除反向代理（模板提交 domain，Go 版按索引删除）
function idcserver_proxydel($params)
{
    parse_str(file_get_contents("php://input"), $post);

    $index = -1;
    if (isset($post['proxy_index']) && $post['proxy_index'] !== '') {
        $index = intval($post['proxy_index']);
    } elseif (isset($post['proxy_id']) && $post['proxy_id'] !== '') {
        $index = intval($post['proxy_id']);
    }
    $domain = trim((string)($post['domain'] ?? ''));

    if ($index < 0) {
        if ($domain === '') {
            return ['status' => 'error', 'msg' => '缺少代理索引或域名参数'];
        }
        $list = idcserver_rawProxyList($params);
        if ($list === null) {
            return ['status' => 'error', 'msg' => '获取反向代理列表失败'];
        }
        foreach ($list as $i => $item) {
            $existing = (string)($item['domain'] ?? $item['web_addr'] ?? '');
            if ($existing === $domain) {
                $index = $i;
                break;
            }
        }
    }

    if ($index < 0) {
        return ['status' => 'error', 'msg' => '未找到要删除的反向代理'];
    }

    $hs_name = idcserver_hostName($params);
    $vm_uuid = idcserver_vmUuid($params);

    $res = idcserver_Curl($params, [
        'url'  => '/api/client/proxys/delete/' . idcserver_path($hs_name) . '/' . idcserver_path($vm_uuid) . '/' . intval($index),
        'type' => 'application/x-www-form-urlencoded',
        'data' => [],
    ], 'DELETE');

    if (isset($res['code']) && $res['code'] == 200) {
        return ['status' => 'success', 'msg' => $res['msg'] ?? '反向代理删除成功'];
    }

    return ['status' => 'error', 'msg' => $res['msg'] ?? '删除反向代理失败'];
}

// 获取反向代理列表
function idcserver_proxylist($params)
{
    $list = idcserver_rawProxyList($params);
    if ($list === null) {
        return ['status' => 'error', 'data' => [], 'msg' => '获取反向代理列表失败'];
    }

    return ['status' => 'success', 'code' => 200, 'data' => $list, 'msg' => '反向代理列表获取成功'];
}

// 检查域名是否可用（Go 版没有 /api/proxy/check，按当前列表判断重复）
function idcserver_proxycheck($params)
{
    parse_str(file_get_contents("php://input"), $post);
    $domain = trim((string)($post['domain'] ?? ($_GET['domain'] ?? ($_POST['domain'] ?? ''))));

    if ($domain === '') {
        return ['status' => 'error', 'msg' => '请输入域名'];
    }

    $list = idcserver_rawProxyList($params);
    if ($list === null) {
        return ['status' => 'error', 'msg' => '检查域名失败'];
    }

    foreach ($list as $item) {
        $existing = (string)($item['domain'] ?? $item['web_addr'] ?? '');
        if ($existing === $domain) {
            return [
                'status' => 'success',
                'code'   => 200,
                'msg'    => '域名已被占用',
                'data'   => ['available' => false, 'reason' => '域名已存在'],
            ];
        }
    }

    return [
        'status' => 'success',
        'code'   => 200,
        'msg'    => '域名可用',
        'data'   => ['available' => true, 'reason' => ''],
    ];
}

// 获取反向代理数量
function idcserver_getProxyCount($params)
{
    $list = idcserver_rawProxyList($params);
    return $list === null ? 0 : count($list);
}