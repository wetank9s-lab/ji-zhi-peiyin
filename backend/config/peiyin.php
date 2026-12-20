<?php
// 配音盒子服务端配置（S0/S1）
// 会员周期、字符额度、保存期为已确认的产品规则；checkout / smsLogin / redeem / inviteEnabled 在真实能力就绪前保持关闭。
// 未发布正式服务协议时不返回 legal 字段，避免前端展示假协议。
// 密钥只从 backend/.env 读取，不写进本文件、前端或仓库。

return [
    // 允许访问用户端 API 的来源（生产改为正式 H5 域名）
    'cors_origins' => [
        'http://localhost:5173',
        'http://127.0.0.1:5173',
        'http://localhost:8000',
        'http://127.0.0.1:8000',
    ],

    // 构建版本号：优先读 runtime/build.json（部署时由 peiyin:build-info 写入），
    // 读不到时退回这里的环境变量。用于线上自查「跑的是哪一版」，非敏感信息。
    'build' => [
        'version'  => env('PEIYIN_BUILD_VERSION', ''),
        'commit'   => env('PEIYIN_BUILD_COMMIT', ''),
        'branch'   => env('PEIYIN_BUILD_BRANCH', ''),
        'built_at' => env('PEIYIN_BUILD_AT', ''),
        'build_id' => env('PEIYIN_BUILD_ID', ''),
    ],

    // GET /v1/config 返回的 PublicConfig
    'public' => [
        'brand'            => '极致配音',
        'maxTextLength'    => 2000,
        'retentionDays'    => 30,
        'trialDays'        => 3,
        'trialCharacters'  => 1000,
        'inviteEnabled'    => false,
        'inviteDays'       => 3,
        'inviteCharacters' => 1000,
        'capabilities'     => [
            'checkout'  => false,
            'smsLogin'  => false,
            'redeem'    => false,
        ],
        'notice'           => '',
        'plans'            => [
            [
                'id'                => 'month',
                'name'              => '月度会员',
                'months'            => 1,
                'priceFen'          => 3900,
                'originalPriceFen'  => 3900,
                'monthlyCharacters' => 20000,
                'promotionLabel'    => '首购 5 折',
            ],
            [
                'id'                => 'quarter',
                'name'              => '季度会员',
                'months'            => 3,
                'priceFen'          => 10900,
                'originalPriceFen'  => 10900,
                'monthlyCharacters' => 20000,
            ],
            [
                'id'                => 'year',
                'name'              => '年度会员',
                'months'            => 12,
                'priceFen'          => 39900,
                'originalPriceFen'  => 39900,
                'monthlyCharacters' => 20000,
            ],
        ],
    ],

    // 音色映射：一个已授权公共音色。speaker 或 resource_id 为空表示尚未配置授权音色，/v1/voices 返回空列表。
    // provider 取值：doubao_v3（豆包语音 V3 SSE，当前）/ volcano（LAS 算子，保留）/ sse_mock（本机模拟，仅开发）。
    //
    // resource_id 必须与音色训练版本匹配（以控制台训练版本与授权信息为准）：
    //   声音复刻 2.0（S_ 开头的复刻音色）→ seed-icl-2.0
    //   声音复刻 1.0                      → seed-icl-1.0
    //   语音合成 2.0（官方公共音色）       → seed-tts-2.0
    // 注意：S_ 前缀只能辅助识别「这是复刻音色」，具体版本仍以控制台为准。
    'voices' => [
        [
            'id'               => 'clear_female',
            'name'             => '清晰女声',
            'description'      => '声音复刻音色 · 适合旁白与讲解',
            'icon'             => 'mic',
            'tone'             => 'warm',
            'provider'         => env('PEIYIN_VOICE_PROVIDER', 'doubao_v3'),
            'operator'         => 'las_tts',
            'operator_version' => 'v1',
            'resource_id'      => env('PEIYIN_VOICE_RESOURCE_ID', ''),
            'speaker'          => env('PEIYIN_VOICE_SPEAKER', ''),
            'model'            => env('PEIYIN_VOICE_MODEL', ''),
            'capabilities'     => ['speed' => true, 'volume' => true, 'pitch' => true],
        ],
    ],

    // 语音合成上游（火山 LAS 语音合成算子）——保留原有实现，供回退使用，当前未启用。
    // endpoint 留空即视为未配置。
    'tts' => [
        'endpoint'     => env('PEIYIN_TTS_ENDPOINT', ''),
        'api_key'      => env('PEIYIN_LAS_API_KEY', ''),
        'timeout'      => 120,
        'connect_timeout' => 10,
        'retry'        => 0,
        'sample_rate'  => 24000,
        'bit_rate'     => 64000,
    ],

    // 语音合成上游（豆包语音 V3 HTTP SSE）——当前启用。
    // 鉴权走请求头 X-Api-Key / X-Api-Resource-Id（新版控制台，不需要 AppID）。
    // 注意：这里的 key 是豆包语音的 API Key，不是 LAS 的 API Key，不要混用。
    'doubao' => [
        'endpoint'        => env('PEIYIN_DOUBAO_ENDPOINT', 'https://openspeech.bytedance.com/api/v3/tts/unidirectional/sse'),
        'api_key'         => env('PEIYIN_DOUBAO_API_KEY', ''),
        'timeout'         => 120,
        'connect_timeout' => 15,
        'retry'           => 0,
        'sample_rate'     => 24000,
        'bit_rate'        => 64000,
    ],

    // 用户端登录
    // sms_enabled 只是「允许开启短信登录」的总闸；实际是否可登录还要看：
    //   短信服务商是否配置（config/sms.php 的 gateways）
    //   用户协议与隐私政策是否已在后台发布（peiyin_setting: legal.terms / legal.privacy）
    'auth' => [
        'sms_enabled'   => (bool)env('PEIYIN_SMS_ENABLED', false),
        'session_hours' => 720,
    ],

    // 私有存储：local 仅本机开发，生产用 cos
    'storage' => [
        'disk'     => env('PEIYIN_STORAGE_DISK', 'local'),
        'url_ttl'  => 600,
        'cos'      => [
            'bucket'     => env('PEIYIN_COS_BUCKET', ''),
            'region'     => env('PEIYIN_COS_REGION', 'ap-shanghai'),
            'secret_id'  => env('PEIYIN_COS_SECRET_ID', ''),
            'secret_key' => env('PEIYIN_COS_SECRET_KEY', ''),
            'prefix'     => 'works',
        ],
    ],

    // 背景音乐：服务端混音使用的可执行文件路径。
    // 只写纯文件名（在 PATH 里查）或绝对路径；不允许出现空格以外的 shell 元字符。
    // 五档增益与滤镜链是代码常量（见 Mixer 与 docs/BG-MUSIC.md），不放这里，避免配置被改乱口径。
    'music' => [
        'ffmpeg'            => env('PEIYIN_FFMPEG', 'ffmpeg'),
        'ffprobe'           => env('PEIYIN_FFPROBE', 'ffprobe'),
        // 首版：服务端混音并发限制为 1（不突破用户任务并发限制，只是混音阶段串行）
        'mix_concurrency'   => 1,
        // 人声中间结果保留时长（小时）：混音失败恢复时复用，超时由清理任务回收
        'intermediate_hours' => 24,
    ],

    // 仅本机开发工具（生产必须关闭：APP_ENV=production 时命令与能力一律拒绝）
    'dev_tools' => [
        'enabled'       => (bool)env('PEIYIN_DEV_TOOLS', true),
        'session_hours' => 24,
    ],
];
