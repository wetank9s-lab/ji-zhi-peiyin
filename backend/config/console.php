<?php
// +----------------------------------------------------------------------
// | 控制台配置
// +----------------------------------------------------------------------
return [
    // 指令定义
    'commands' => [
        'peiyin:dev-session' => \app\command\PeiyinDevSession::class,
        'peiyin:worker'      => \app\command\PeiyinWorker::class,
        'peiyin:cleanup'     => \app\command\PeiyinCleanup::class,
        'peiyin:doctor'      => \app\command\PeiyinDoctor::class,
        'peiyin:cos-check'   => \app\command\PeiyinCosCheck::class,
        'peiyin:build-info'  => \app\command\PeiyinBuildInfo::class,
        // S2
        'peiyin:grant-periods' => \app\command\PeiyinGrantPeriods::class,
        'peiyin:admin-grant'   => \app\command\PeiyinAdminGrant::class,
        'peiyin:redeem-batch'  => \app\command\PeiyinRedeemBatch::class,
        'peiyin:sms-test'      => \app\command\PeiyinSmsTest::class,
        'peiyin:menu-sync'     => \app\command\PeiyinMenuSync::class,
        // S2.5
        'peiyin:synth-migrate' => \app\command\PeiyinSynthMigrate::class,
        'peiyin:queue-status'  => \app\command\PeiyinQueueStatus::class,
        // 音色标签
        'peiyin:voice-tag-migrate' => \app\command\PeiyinVoiceTagMigrate::class,
        // S4：支付查单补偿（通知丢失/乱序时收敛到渠道真实结果）
        'peiyin:pay-reconcile' => \app\command\PeiyinPayReconcile::class,
        // 背景音乐：FFmpeg/ffprobe 处理能力检查（PHP-FPM 禁用 proc_open，只能 CLI 探测后写缓存）
        'peiyin:music-capability' => \app\command\PeiyinMusicCapability::class,
        // 背景音乐：补齐 HTTP 侧建下的待确认记录（同一原因，正式 ffprobe 只能在 CLI 跑）
        'peiyin:music-probe' => \app\command\PeiyinMusicProbe::class,
    ],
];
