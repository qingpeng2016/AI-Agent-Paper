<?php

use Symfony\Component\Yaml\Yaml;

// 获取当前 Git 分支（web-pc 可能在 monorepo 子目录，向上查找 .git/HEAD）
$getCurrentBranch = static function (): string {
    $dir = dirname(__DIR__);
    for ($i = 0; $i < 10; $i++) {
        $headFile = $dir . '/.git/HEAD';
        if (is_readable($headFile)) {
            $gitHead = file_get_contents($headFile);
            if ($gitHead && preg_match('/ref: refs\/heads\/(.*)/', $gitHead, $matches)) {
                return trim($matches[1]);
            }
        }
        $parent = dirname($dir);
        if ($parent === $dir) {
            break;
        }
        $dir = $parent;
    }
    // 无 .git（如本地 php -S 子目录、或未挂载仓库的镜像）按非生产处理；生产部署请设 APP_ENV=prod
    return 'local';
};

// 环境名称规范化映射
$normalizeEnvironment = static function (string $envName): string {
    $envMapping = [
        'main' => 'prod',
        'master' => 'prod',
        'production' => 'prod',
        'prod' => 'prod',
        'develop' => 'develop',
        'dev' => 'develop',
        'development' => 'develop',
        'local' => 'local',
        'test' => 'test',
    ];
    
    return $envMapping[strtolower($envName)] ?? 'local';
};

// 本地开发读取本机连接凭据，生产部署继续使用 YAML 和现有环境变量。
$gitBranch = $getCurrentBranch();
$env = getenv('APP_ENV');
$appEnv = $env !== false && $env !== '' ? $normalizeEnvironment($env) : null;
$isProduction = $appEnv === 'prod' || ($appEnv === null && in_array(strtolower($gitBranch), ['master', 'prod'], true));
$currentEnv = $isProduction ? 'prod' : (($appEnv === 'test' || strtolower($gitBranch) === 'test') ? 'test' : 'local');

$yamlFile = dirname(__DIR__) . '/conf/database-' . $currentEnv . '.yaml';
if (!file_exists($yamlFile)) {
    throw new \RuntimeException("Database configuration file not found: {$yamlFile}");
}
$connections = Yaml::parseFile($yamlFile);
if (!is_array($connections)) {
    $connections = [];
}

if (!$isProduction) {
    $override = getenv('FIZZPAY_DB_CONFIG');
    $clientFile = $override ?: getenv('HOME') . '/Library/Application Support/FizzPay/MySQL/client.cnf';
    if ($override && !is_readable($clientFile)) {
        throw new \RuntimeException('无法读取 FIZZPAY_DB_CONFIG 指定的 MySQL 客户端配置');
    }
    if (is_readable($clientFile)) {
        $client = parse_ini_file($clientFile, true, INI_SCANNER_RAW)['client'] ?? [];
        if (!isset($client['host'], $client['port'], $client['database'], $client['user'], $client['password'])) {
            throw new \RuntimeException('本机 MySQL 客户端配置缺少连接字段');
        }
        $local = [
            'hostname' => $client['host'],
            'hostport' => $client['port'],
            'database' => getenv('AIPAPER_DB') ?: $client['database'],
            'username' => $client['user'],
            'password' => $client['password'],
        ];
        foreach (['mysql', 'db_fizzpay'] as $connectionName) {
            $connections[$connectionName] = array_replace($connections[$connectionName], $local);
        }
    }
}

// ===== 读取外部 API 配置 =====
$externalApiConfig = [];
if (isset($connections['external_api']) && is_array($connections['external_api'])) {
    $externalApiConfig = $connections['external_api'];
    unset($connections['external_api']);
}

// ===== 读取 Bitfinex 理财引擎 fund API 配置 =====
$fundApiConfig = [];
if (isset($connections['fund_api']) && is_array($connections['fund_api'])) {
    $fundApiConfig = $connections['fund_api'];
    unset($connections['fund_api']);
}

// ===== 读取 Jenkins 构建触发配置（SO 文件配置页「热更新」按钮用）=====
$jenkinsConfig = [];
if (isset($connections['jenkins']) && is_array($connections['jenkins'])) {
    $jenkinsConfig = $connections['jenkins'];
    unset($connections['jenkins']);
}

// ===== 读取 ClickHouse 配置（数据中心配置中心 / 归一化数据查询页使用）=====
$clickhouseConfig = [];
if (isset($connections['clickhouse']) && is_array($connections['clickhouse'])) {
    $clickhouseConfig = $connections['clickhouse'];
    unset($connections['clickhouse']);
}

// ===== 读取体育做市对冲测试回测服务地址（SO调用按钮内部 HTTP 调用用）=====
$soServiceConfig = [];
if (isset($connections['so_service']) && is_array($connections['so_service'])) {
    $soServiceConfig = $connections['so_service'];
    unset($connections['so_service']);
}

// 支持环境变量覆盖（推荐生产使用）：SO_SERVICE_HOST / SO_SERVICE_PORT
$soServiceHost = getenv('SO_SERVICE_HOST');
if ($soServiceHost !== false && $soServiceHost !== '') {
    $soServiceConfig['host'] = $soServiceHost;
}
$soServicePort = getenv('SO_SERVICE_PORT');
if ($soServicePort !== false && $soServicePort !== '') {
    $soServiceConfig['port'] = $soServicePort;
}

$defaultMysqlConnection = [
    'type'            => 'mysql',
    'hostname'        => '',
    'database'        => '',
    'username'        => '',
    'password'        => '',
    'hostport'        => '',
    'params'          => [],
    'charset'         => 'utf8mb4',
    'prefix'          => '',
    'deploy'          => 0,
    'rw_separate'     => false,
    'master_num'      => 1,
    'slave_no'        => '',
    'fields_strict'   => true,
    'break_reconnect' => false,
    'trigger_sql'     => true,
];

// 生产配置依赖环境变量注入。若外部挂载的 YAML 缺少 mysql 节点，
// 这里兜底创建默认连接，避免登录页 sysconf 读取主库时直接报配置未定义。
if ($isProduction) {
    foreach (['mysql', 'db_pay2', 'db_pay3'] as $connName) {
        if (!isset($connections[$connName]) || !is_array($connections[$connName])) {
            $connections[$connName] = $defaultMysqlConnection;
        }
    }
}

// ===== test：服务器部署用 DB_* / DB_*_FIZZPAY 注入（conf/database-test.yaml 默认为空）=====
if ($currentEnv === 'test') {
    $dbHost = getenv('DB_HOST');
    $dbPort = getenv('DB_PORT');
    $dbDatabase = getenv('DB_DATABASE');
    $dbUsername = getenv('DB_USERNAME');
    $dbPassword = getenv('DB_PASSWORD');
    foreach (['mysql', 'db_fizzpay'] as $connName) {
        if (!isset($connections[$connName]) || !is_array($connections[$connName])) {
            $connections[$connName] = $defaultMysqlConnection;
        }
        if ($dbHost !== false && $dbHost !== '') {
            $connections[$connName]['hostname'] = $dbHost;
        }
        if ($dbPort !== false && $dbPort !== '') {
            $connections[$connName]['hostport'] = $dbPort;
        }
        if ($connName === 'mysql' && $dbDatabase !== false && $dbDatabase !== '') {
            $connections[$connName]['database'] = $dbDatabase;
        }
        if ($connName === 'db_fizzpay') {
            $connections[$connName]['database'] = getenv('DB_DATABASE_FIZZPAY') ?: ($dbDatabase ?: 'fizzpay');
            $fpUser = getenv('DB_USERNAME_FIZZPAY');
            $fpPwd = getenv('DB_PASSWORD_FIZZPAY');
            $connections[$connName]['username'] = ($fpUser !== false && $fpUser !== '') ? $fpUser : ($dbUsername ?: '');
            $connections[$connName]['password'] = ($fpPwd !== false && $fpPwd !== '') ? $fpPwd : ($dbPassword ?: '');
        } else {
            if ($dbUsername !== false && $dbUsername !== '') {
                $connections[$connName]['username'] = $dbUsername;
            }
            if ($dbPassword !== false && $dbPassword !== '') {
                $connections[$connName]['password'] = $dbPassword;
            }
        }
    }
}

// ===== master/prod：从环境变量读取数据库配置 =====
if ($isProduction && isset($connections['mysql']) && isset($connections['db_pay2'])) {
    // develop/prod 环境优先使用环境变量
    $dbHost = getenv('DB_HOST');
    if ($dbHost !== false && $dbHost !== '') {
        $connections['mysql']['hostname'] = $dbHost;
        $connections['db_pay2']['hostname'] = $dbHost; // 同时覆盖第二个数据库的主机地址
        $connections['db_pay3']['hostname'] = $dbHost; // 同时覆盖第3个数据库的主机地址
    }
    
    $dbPort = getenv('DB_PORT');
    if ($dbPort !== false && $dbPort !== '') {
        $connections['mysql']['hostport'] = $dbPort;
        $connections['db_pay2']['hostport'] = $dbPort; // 同时覆盖第二个数据库的端口
        $connections['db_pay3']['hostport'] = $dbPort; // 同时覆盖第3个数据库的端口
    }
    
    $dbDatabase = getenv('DB_DATABASE');
    if ($dbDatabase !== false && $dbDatabase !== '') {
        $connections['mysql']['database'] = $dbDatabase;
        $connections['db_pay2']['database'] = $dbDatabase; // 同时覆盖第二个数据库的名称
        //$connections['db_pay3']['database'] = 'fgmm_self_mm'; // 同时覆盖第3个数据库的名称
        $connections['db_pay3']['database'] = getenv('DB_DATABASE_UAT_SELF_MM') ?: 'fgmm_self_mm'; // 优先使用 DB_DATABASE_SELF_MM 环境变量，否则使用 DB_DATABASE
    }
    
    $dbUsername = getenv('DB_USERNAME');
    if ($dbUsername !== false && $dbUsername !== '') {
        $connections['mysql']['username'] = $dbUsername;
        $connections['db_pay2']['username'] = $dbUsername; // 同时覆盖第二个数据库的用户名
        $connections['db_pay3']['username'] = $dbUsername; // 同时覆盖第3个数据库的用户名
    }
    
    $dbPassword = getenv('DB_PASSWORD');
    if ($dbPassword !== false && $dbPassword !== '') {
        $connections['mysql']['password'] = $dbPassword;
        $connections['db_pay2']['password'] = $dbPassword; // 同时覆盖第二个数据库的密码
        $connections['db_pay3']['password'] = $dbPassword; // 同时覆盖第二个数据库的密码
    }

    if (isset($connections['db_rmpd'])) {
        $connections['db_rmpd']['hostname'] = $dbHost ?: '';
        $connections['db_rmpd']['hostport'] = $dbPort ?: '';
        $connections['db_rmpd']['database'] = getenv('DB_DATABASE_RMPD') ?: 'fgmm_strategy_rmpd';
        $connections['db_rmpd']['username'] = $dbUsername ?: '';
        $connections['db_rmpd']['password'] = $dbPassword ?: '';
    }

    if (isset($connections['db_bitfinex'])) {
        $connections['db_bitfinex']['hostname'] = $dbHost ?: '';
        $connections['db_bitfinex']['hostport'] = $dbPort ?: '';
        $connections['db_bitfinex']['database'] = getenv('DB_DATABASE_BITFINEX') ?: 'fgmm_strategy_bitfinex';
        // 可选独立账号（与 mysql 主库的 DB_USERNAME / DB_PASSWORD 不同2221）
        $dbBitfinexUser = getenv('DB_USERNAME_BITFINEX');
        $dbBitfinexPwd  = getenv('DB_PASSWORD_BITFINEX');
        $connections['db_bitfinex']['username'] = ($dbBitfinexUser !== false && $dbBitfinexUser !== '')
            ? $dbBitfinexUser
            : ($dbUsername ?: '');
        $connections['db_bitfinex']['password'] = ($dbBitfinexPwd !== false && $dbBitfinexPwd !== '')
            ? $dbBitfinexPwd
            : ($dbPassword ?: '');
    }

    if (isset($connections['db_sc_arb'])) {
        $connections['db_sc_arb']['hostname'] = $dbHost ?: '';
        $connections['db_sc_arb']['hostport'] = $dbPort ?: '';
        $connections['db_sc_arb']['database'] = getenv('DB_DATABASE_SC_ARB') ?: 'mojo_strategy_sc_arb';
        // 可选独立账号（与 mysql 主库的 DB_USERNAME / DB_PASSWORD 不同）
        $dbScArbUser = getenv('DB_USERNAME_SC_ARB');
        $dbScArbPwd  = getenv('DB_PASSWORD_SC_ARB');
        $connections['db_sc_arb']['username'] = ($dbScArbUser !== false && $dbScArbUser !== '')
            ? $dbScArbUser
            : ($dbUsername ?: '');
        $connections['db_sc_arb']['password'] = ($dbScArbPwd !== false && $dbScArbPwd !== '')
            ? $dbScArbPwd
            : ($dbPassword ?: '');
    }

    if (isset($connections['db_fizzpay'])) {
        $connections['db_fizzpay']['hostname'] = $dbHost ?: '';
        $connections['db_fizzpay']['hostport'] = $dbPort ?: '';
        $connections['db_fizzpay']['database'] = getenv('DB_DATABASE_FIZZPAY') ?: 'mojopay';
        $dbFizzpayUser = getenv('DB_USERNAME_FIZZPAY');
        $dbFizzpayPwd  = getenv('DB_PASSWORD_FIZZPAY');
        $connections['db_fizzpay']['username'] = ($dbFizzpayUser !== false && $dbFizzpayUser !== '')
            ? $dbFizzpayUser
            : ($dbUsername ?: '');
        $connections['db_fizzpay']['password'] = ($dbFizzpayPwd !== false && $dbFizzpayPwd !== '')
            ? $dbFizzpayPwd
            : ($dbPassword ?: '');
    }

    if (isset($connections['db_arbopp'])) {
        $connections['db_arbopp']['hostname'] = "54.151.158.221";
        $connections['db_arbopp']['hostport'] = $dbPort ?: '';
        $connections['db_arbopp']['database'] = getenv('DB_DATABASE_ARBOPP') ?: 'fgmm_strategy_less_one';
        $dbArboppUser = "mm";
        $dbArboppPwd  = "2kHjniEMBGh7rRWz";
        $connections['db_arbopp']['username'] = ($dbArboppUser !== false && $dbArboppUser !== '')
            ? $dbArboppUser
            : ($dbUsername ?: '');
        $connections['db_arbopp']['password'] = ($dbArboppPwd !== false && $dbArboppPwd !== '')
            ? $dbArboppPwd
            : ($dbPassword ?: '');
    }

    // 控制库（fgmm_runtime）：保存 sys_sharding_config / sys_market_sharding_index 等分片路由表1
    // 与 mysql / db_pay2 共享 host/port/凭证；database schema 名写死在 YAML，不读 env
    // （和 db_rmpd 不同——它的 DB_DATABASE_RMPD 是历史遗留，db_fgmm_runtime 这里选了更简单的 YAML 路线）
    if (isset($connections['db_fgmm_runtime'])) {
        $connections['db_fgmm_runtime']['hostname'] = $dbHost ?: '';
        $connections['db_fgmm_runtime']['hostport'] = $dbPort ?: '';
        $dbRuntimeUser = getenv('DB_USERNAME_FGMM_RUNTIME');
        $dbRuntimePwd  = getenv('DB_PASSWORD_FGMM_RUNTIME');
        $connections['db_fgmm_runtime']['username'] = ($dbRuntimeUser !== false && $dbRuntimeUser !== '')
            ? $dbRuntimeUser
            : ($dbUsername ?: '');
        $connections['db_fgmm_runtime']['password'] = ($dbRuntimePwd !== false && $dbRuntimePwd !== '')
            ? $dbRuntimePwd
            : ($dbPassword ?: '');
        // database 保持 YAML 中写死的值（prod: uat_fgmm1_runtime / develop: fgmm_runtime）
    }

    // 数据源配置中心（fgmm_data）：供 data 模块维护 fgmm-data 配置表。
    // 快盘回测库（fgmm_f_backtest）：f_market_config / f_market / f_placement 三表
    // 回测库独立部署（45.45），hostname/port/账号一律以 YAML 为准，不跟随主库 DB_HOST 覆盖
    // （否则测试环境 configmap 的 DB_HOST=172.16.39.253 会把回测库也指向 Dev-DB，页面读到旧库数据）。
    // 如需运维侧临时覆盖，可单独设置 DB_HOST_F_BACKTEST / DB_PORT_F_BACKTEST /
    // DB_USERNAME_F_BACKTEST / DB_PASSWORD_F_BACKTEST / DB_DATABASE_F_BACKTEST。
    if (isset($connections['db_f_backtest'])) {
        $dbBtHost = getenv('DB_HOST_F_BACKTEST');
        $dbBtPort = getenv('DB_PORT_F_BACKTEST');
        $dbBtUser = getenv('DB_USERNAME_F_BACKTEST');
        $dbBtPwd  = getenv('DB_PASSWORD_F_BACKTEST');
        $dbBtDb   = getenv('DB_DATABASE_F_BACKTEST');
        if ($dbBtHost !== false && $dbBtHost !== '') {
            $connections['db_f_backtest']['hostname'] = $dbBtHost;
        }
        if ($dbBtPort !== false && $dbBtPort !== '') {
            $connections['db_f_backtest']['hostport'] = $dbBtPort;
        }
        if ($dbBtUser !== false && $dbBtUser !== '') {
            $connections['db_f_backtest']['username'] = $dbBtUser;
        }
        if ($dbBtPwd !== false && $dbBtPwd !== '') {
            $connections['db_f_backtest']['password'] = $dbBtPwd;
        }
        if ($dbBtDb !== false && $dbBtDb !== '') {
            $connections['db_f_backtest']['database'] = $dbBtDb;
        }
        // 未设置独立 env 时保留 YAML 中的 hostname/port/账号（45.45 + uat_mm）
    }

    // 快盘策略打包参数库（fgmm_f_data）：placement_params 铺单参数表（SO 文件配置页用）
    // 与 db_f_backtest 同一 host/port/账号/密码，只保留独立 database schema。
    if (isset($connections['db_f_data'])) {
        if (isset($connections['db_f_backtest'])) {
            foreach (['hostname', 'hostport', 'username', 'password'] as $field) {
                if (array_key_exists($field, $connections['db_f_backtest'])) {
                    $connections['db_f_data'][$field] = $connections['db_f_backtest'][$field];
                }
            }
        }
    }

    // $dbHost_2 = getenv('DB_HOST_2'); // 环境变量#2
    // if ($dbHost_2 !== false && $dbHost_2 !== '') {
    //     $connections['db_pay2']['hostname'] = $dbHost_2;
    // }
    // $dbPort_2 = getenv('DB_PORT_2');
    // if ($dbPort_2 !== false && $dbPort_2 !== '') {
    //     $connections['db_pay2']['hostport'] = $dbPort_2;
    // }
    // $dbDatabase_2 = getenv('DB_DATABASE_2');
    // if ($dbDatabase_2 !== false && $dbDatabase_2 !== '') {
    //     $connections['db_pay2']['database'] = $dbDatabase_2;
    // }
    // $dbUsername_2 = getenv('DB_USERNAME_2');
    // if ($dbUsername_2 !== false && $dbUsername_2 !== '') {
    //     $connections['db_pay2']['username'] = $dbUsername_2;
    // }
    // $dbPassword_2 = getenv('DB_PASSWORD_2');
    // if ($dbPassword_2 !== false && $dbPassword_2 !== '') {
    //     $connections['db_pay2']['password'] = $dbPassword_2;
    // }
}

// SO 快盘 PNL 只读库默认采用 YAML；本地联调可显式覆盖到测试库。
// 密码仅从部署环境变量注入，不复用主库 DB_PASSWORD，也不在仓库中保存明文。
if ($isProduction && isset($connections['db_fastbook'])) {
    foreach ([
        'DB_HOST_SO_DATA' => 'hostname',
        'DB_PORT_SO_DATA' => 'hostport',
        'DB_DATABASE_SO_DATA' => 'database',
        'DB_USERNAME_SO_DATA' => 'username',
    ] as $envKey => $field) {
        $value = getenv($envKey);
        if ($value !== false && $value !== '') {
            $connections['db_fastbook'][$field] = $value;
        }
    }
    $dbSoDataPassword = getenv('DB_PASSWORD_SO_DATA');
    $connections['db_fastbook']['password'] = ($dbSoDataPassword !== false && $dbSoDataPassword !== '')
        ? $dbSoDataPassword
        : '';
}

$fundApiBaseUrl = getenv('FUND_API_BASE_URL');
if ($fundApiBaseUrl !== false && $fundApiBaseUrl !== '') {
    $fundApiConfig['base_url'] = $fundApiBaseUrl;
}
$fundApiAuthKey = getenv('FUND_API_AUTH_KEY');
if ($fundApiAuthKey !== false && $fundApiAuthKey !== '') {
    $fundApiConfig['auth_key'] = $fundApiAuthKey;
}

// Jenkins 配置支持环境变量覆盖（生产环境推荐）
$jenkinsUrl = getenv('JENKINS_URL');
if ($jenkinsUrl !== false && $jenkinsUrl !== '') {
    $jenkinsConfig['url'] = $jenkinsUrl;
}
$jenkinsUser = getenv('JENKINS_USER');
if ($jenkinsUser !== false && $jenkinsUser !== '') {
    $jenkinsConfig['user'] = $jenkinsUser;
}
$jenkinsToken = getenv('JENKINS_TOKEN');
if ($jenkinsToken !== false && $jenkinsToken !== '') {
    $jenkinsConfig['token'] = $jenkinsToken;
}

// ClickHouse 支持环境变量覆盖；PHP 后台查询走 HTTP 端口。
foreach ([
    'DATA_CLICKHOUSE_ADDR' => 'addr',
    'CLICKHOUSE_ADDR' => 'addr',
    'CLICKHOUSE_HOST' => 'host',
    'CLICKHOUSE_PORT' => 'port',
    'CLICKHOUSE_HTTP_PORT' => 'http_port',
    'DATA_CLICKHOUSE_HTTP_PORT' => 'http_port',
    'CLICKHOUSE_DATABASE' => 'database',
    'DATA_CLICKHOUSE_DATABASE' => 'database',
    'CLICKHOUSE_USERNAME' => 'username',
    'DATA_CLICKHOUSE_USER' => 'user',
    'CLICKHOUSE_PASSWORD' => 'password',
    'DATA_CLICKHOUSE_PASSWORD' => 'password',
] as $envName => $field) {
    $envValue = getenv($envName);
    if ($envValue !== false && $envValue !== '') {
        $clickhouseConfig[$field] = $envValue;
    }
}

// 动态设置一些 PHP 函数生成的值
if (isset($connections['mysql'])) {
    $connections['mysql']['fields_cache'] = isOnline();
}
if (isset($connections['sqlite'])) {
    $connections['sqlite']['database'] = syspath('database/sqlite.db');
}

return [
    // 默认使用的数据库连接配置
    'default' => 'mysql',
    // 自定义时间查询规则
    'time_query_rule' => [],
    // 自动写入时间戳字段
    'auto_timestamp' => true,
    // 时间字段取出后的默认时间格式
    'datetime_format' => 'Y-m-d H:i:s',
    // 数据库连接配置信息
    'connections' => $connections,
    // 外部登录 API 配置信息
    'external_api' => $externalApiConfig,
    // Bitfinex 理财引擎 fund API（3.6.3 申购/赎回）
    'fund_api' => $fundApiConfig,
    // Jenkins 构建触发配置（热更新按钮）
    'jenkins' => $jenkinsConfig,
    // ClickHouse 查询配置（数据中心配置中心 / normalized 只读页）
    'clickhouse' => $clickhouseConfig,
    // 体育做市对冲测试回测服务地址（SO调用按钮内部 HTTP 调用用）
    'so_service' => $soServiceConfig,
];
