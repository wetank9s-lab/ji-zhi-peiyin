<?php
declare (strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Config;
use think\facade\Db;
use app\common\service\peiyin\Smsbao;
use app\common\service\peiyin\Voices;

/**
 * 真实联调自检：把「还差哪些字段」列清楚，不打印任何密钥。
 *
 * 用法：php think peiyin:doctor
 * 退出码 0 = 具备真实联调条件；1 = 仍缺配置（处于模拟/半配置状态）
 */
class PeiyinDoctor extends Command
{
    /** 短信通道是否真的成功下发过（配置填写不算） */
    protected bool $smsVerified = false;

    /** 与 mock 占位值相同即视为未真正配置 */
    protected const MOCK_PLACEHOLDERS = ['seed-tts-2.0', 'mock_female'];

    protected function configure(): void
    {
        $this->setName('peiyin:doctor')->setDescription('检查真实联调用到的配置是否齐全（不输出密钥）');
    }

    /**
     * 鉴权取值自查：只看来源与格式，不打网络、不打印任何密钥内容。
     *
     * 目的：排除「读的是 api-key-日期 这个名称而不是密钥值」「首尾空白/换行/多余引号」
     * 「值里已经带了 Bearer 导致重复」「同名环境变量或配置缓存覆盖 .env」这几类问题。
     * 注意：不以 UUID 之类的格式作为有效性判断标准。
     */
    /**
     * 短信登录自查：把「配置填了」和「服务真的能用」分开报。
     *
     * 只要密钥存在就说「短信可用」是错的——服务商侧还要求签名与模板通过审核，
     * 这里只能证明配置文件有值，不能证明发得出去。是否发成功过看短信验证记录。
     */
    protected function auditSms(Output $output, array &$notes): void
    {
        $cfg    = Smsbao::config();
        $status = Smsbao::status();

        $sentCount   = (int)Db::name('peiyin_sms_code')->whereNotNull('sent_at')->count();
        $acceptCount = (int)Db::name('peiyin_sms_code')->where('result_code', '0')->count();
        $unknown     = (int)Db::name('peiyin_sms_code')->where('result_code', 'unknown')->count();

        $output->writeln('');
        $output->writeln('<info>短信登录（短信宝）：配置 / 报备 / 受理 / 收件分四项记录</info>');

        $output->writeln('  [配置] 通道开关     = ' . ($cfg['enabled'] ? '开启' : '关闭'));
        $output->writeln('  [配置] 账号 u       = ' . ($cfg['account'] !== '' ? '已填写' : '未填写'));
        $output->writeln('  [配置] 凭据类型     = ' . ($cfg['credential_type'] === 'password' ? 'password（提交前 MD5）' : 'api_key（原样提交）'));
        $output->writeln('  [配置] 凭据 p       = ' . ($cfg['credential'] !== '' ? '已填写' : '未填写'));
        $output->writeln('  [配置] 签名         = ' . $cfg['signature']);
        $output->writeln('  [配置] 产品 ID g    = ' . ($cfg['product_id'] !== '' ? $cfg['product_id'] : '未填（走通用产品）'));
        $output->writeln('  [配置] 整体就绪     = ' . (Smsbao::configured() ? '是' : '否（缺账号或凭据）'));

        $tplMap = ['reported' => '已报备（5 秒级通道）', 'unreported' => '未报备（速度较慢）', 'unknown' => '未记录'];
        $output->writeln('  [报备] 模板状态     = ' . ($tplMap[$status['template_status']] ?? '未记录') . '（平台侧状态需人工记录，接口不返回）');

        $output->writeln('  [受理] 平台返回 0   = ' . $acceptCount . ' 条');
        $output->writeln('  [受理] 最近返回码   = ' . ($status['last_result'] !== '' ? $status['last_result'] : '—') . ' @ ' . ($status['last_result_at'] !== '' ? $status['last_result_at'] : '—'));
        $output->writeln('  [受理] 结果不明     = ' . $unknown . ' 条（网络层失败，未自动重发）');
        $output->writeln('  [受理] 受理次数累计 = ' . $status['accept_count']);

        $delivery = $status['delivery_confirmed_at'] !== ''
            ? ($status['delivery_confirmed_at'] . '（记录 #' . ($status['delivery_record_id'] ?: '—') . '，确认人 ' . ($status['delivery_operator'] ?: '—') . '）')
            : '未确认（受理不等于收到）';
        $output->writeln('  [送达] 收件确认     = ' . $delivery);

        $this->smsVerified = $status['delivery_confirmed_at'] !== '';

        if (!Smsbao::configured()) {
            $notes[] = '短信宝通道未配置：账号或凭据为空，无法发送';
        } elseif (!$this->smsVerified) {
            $notes[] = '短信通道未完成送达确认：平台受理与用户实收是两件事，需收到后人工记录';
        }
    }

    protected function auditAuth(Output $output, string $envName = 'PEIYIN_DOUBAO_API_KEY', string $configPath = 'peiyin.doubao.api_key', bool $isBearer = false): void
    {
        $envFile = root_path() . '.env';
        $raw     = is_file($envFile) ? (string)file_get_contents($envFile) : '';

        $output->writeln('');
        $output->writeln('<info>鉴权取值自查（' . $envName . '，不显示密钥内容）</info>');
        $output->writeln('  .env 路径           : ' . $envFile);
        $output->writeln('  .env 修改时间       : ' . (is_file($envFile) ? date('Y-m-d H:i:s', filemtime($envFile)) : '文件不存在'));

        // 1) 原始文件里该配置出现了几次（重复定义会导致「改了不生效」）
        $hits = preg_match_all('/^\s*' . preg_quote($envName, '/') . '\s*=/m', $raw);
        $output->writeln('  .env 中 Key 定义次数 : ' . $hits . ($hits > 1 ? ' ✘ 重复定义' : ' ✔'));

        // 2) 原始值格式
        $rawValue = null;
        if (preg_match('/^\s*' . preg_quote($envName, '/') . '\s*=(.*)$/m', $raw, $m)) {
            $rawValue = $m[1];
        }
        if ($rawValue === null) {
            $output->writeln('  .env 中的 Key 行     : 未找到 ✘');
        } else {
            $v      = trim($rawValue);
            $issues = [];

            if ($v === '') {
                $issues[] = '值为空';
            }
            if (preg_match('/^["\']/', $v) || preg_match('/["\']$/', $v)) {
                $issues[] = '值被引号包住';
            }
            if (stripos($v, 'Bearer') !== false) {
                $issues[] = '值里已经含 Bearer（会拼成 Bearer Bearer …）';
            }
            if (preg_match('/^api-key-\d{6,}/i', $v)) {
                $issues[] = '值看起来是「api-key-日期」这种名称，而不是密钥本身';
            }
            if ($v !== $rawValue && rtrim($rawValue) !== $rawValue) {
                // 行尾多余空白（Windows 换行已在外层 split 处理，这里只剩空格/制表）
                $issues[] = '行尾有多余空白';
            }
            if (strpos($v, "\t") !== false) {
                $issues[] = '值里含制表符';
            }

            $output->writeln('  Key 原始值字符数     : ' . mb_strlen($v)
                . '（去掉配置分隔空格后计）');
            $output->writeln('  Key 格式检查         : ' . ($issues ? '✘ ' . implode('；', $issues) : '✔ 无空白/引号/Bearer/名称误用'));
        }

        // 3) 运行期实际取到的值（ThinkPHP env → config）
        $runtimeKey = (string)$this->cfg($configPath);
        $trimmed    = trim($runtimeKey);
        $runtimeIssues = [];
        if ($runtimeKey === '') {
            $runtimeIssues[] = '运行期取值为空';
        }
        if ($runtimeKey !== $trimmed) {
            $runtimeIssues[] = '运行期值首尾有空白';
        }
        if (stripos($runtimeKey, 'Bearer') !== false) {
            $runtimeIssues[] = '运行期值含 Bearer';
        }
        if (preg_match('/^api-key-\d{6,}/i', $trimmed)) {
            $runtimeIssues[] = '运行期值是名称而非密钥';
        }
        $output->writeln('  运行期 Key 字符数     : ' . mb_strlen($runtimeKey)
            . ($runtimeIssues ? ' ✘ ' . implode('；', $runtimeIssues) : ' ✔ 与 .env 一致、无多余字符'));

        // 4) 是否有同名系统环境变量覆盖 .env
        $osKey = getenv($envName);
        if ($osKey === false || $osKey === '') {
            $output->writeln('  系统环境变量覆盖     : 无 ✔（只从 .env 读取）');
        } else {
            $same = ($osKey === $runtimeKey);
            $output->writeln('  系统环境变量覆盖     : 存在同名变量，'
                . ($same ? '与 .env 取值相同 ✔' : '与 .env 取值不同 ✘ 可能覆盖配置'));
        }

        // 5) 配置缓存
        $cached = is_file(root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'config.php');
        $output->writeln('  配置缓存文件         : ' . ($cached ? '存在 ✘ 建议清理 runtime/config.php' : '无 ✔'));

        // 6) 请求头拼装方式提示（不打印头内容）
        if ($isBearer) {
            $output->writeln('  鉴权头拼装           : Authorization = Bearer + 空格 + Key'
                . ($runtimeKey !== '' && stripos($runtimeKey, 'Bearer') !== false ? ' ✘ 值本身已含 Bearer' : ' ✔'));
        } else {
            $output->writeln('  鉴权头拼装           : X-Api-Key = Key 原样写入（不加 Bearer）'
                . ($runtimeKey !== '' && stripos($runtimeKey, 'Bearer') !== false ? ' ✘ 值里混入了 Bearer' : ' ✔'));
        }

        // 7) 当前值指纹（只给前后各 2 位，便于你比对是哪一把，不泄露完整值）
        if (mb_strlen($trimmed) >= 8) {
            $output->writeln('  Key 指纹             : '
                . mb_substr($trimmed, 0, 2) . '****' . mb_substr($trimmed, -2)
                . '（仅用于你确认用的是哪一把）');
        }
    }

    protected function cfg(string $key)
    {
        return Config::get($key, '');
    }

    protected function execute(Input $input, Output $output): int
    {
        $voice    = ((array)Config::get('peiyin.voices', []))[0] ?? [];
        $tts      = (array)Config::get('peiyin.tts', []);
        $doubao   = (array)Config::get('peiyin.doubao', []);
        $storage  = (array)Config::get('peiyin.storage', []);
        $cos      = (array)($storage['cos'] ?? []);
        $devTools = Voices::devToolsEnabled();

        $provider   = (string)($voice['provider'] ?? '');
        $speaker    = trim((string)($voice['speaker'] ?? ''));
        $resourceId = trim((string)($voice['resource_id'] ?? ''));
        $disk       = (string)($storage['disk'] ?? 'local');

        // 按当前 provider 选出真正生效的上游配置，避免把豆包的 key 叫成 LAS key
        $isDoubao = ($provider === 'doubao_v3');
        $upstream = $isDoubao
            ? [
                'label'    => '豆包语音 V3 HTTP SSE',
                'endpoint' => trim((string)($doubao['endpoint'] ?? '')),
                'api_key'  => trim((string)($doubao['api_key'] ?? '')),
                'env_ep'   => 'PEIYIN_DOUBAO_ENDPOINT',
                'env_key'  => 'PEIYIN_DOUBAO_API_KEY',
                'official' => 'https://openspeech.bytedance.com/api/v3/tts/unidirectional/sse',
            ]
            : [
                'label'    => '火山 LAS 算子（las_tts）',
                'endpoint' => trim((string)($tts['endpoint'] ?? '')),
                'api_key'  => trim((string)($tts['api_key'] ?? '')),
                'env_ep'   => 'PEIYIN_TTS_ENDPOINT',
                'env_key'  => 'PEIYIN_LAS_API_KEY',
                'official' => 'https://operator.las.cn-beijing.volces.com/api/v1/process',
            ];

        $endpoint = $upstream['endpoint'];
        $apiKey   = $upstream['api_key'];

        $missing = [];
        $notes   = [];

        $output->writeln('<info>== 极致配音配置自检（不显示密钥值）==</info>');
        $output->writeln('配置文件：backend/.env（密钥只写这里，勿提交、勿在聊天中发送）');
        $output->writeln('');

        // ---- 语音上游 ----
        $output->writeln('语音上游（' . $upstream['label'] . '）');
        $output->writeln('  PEIYIN_VOICE_PROVIDER   = ' . ($provider ?: '(空)'));
        $output->writeln('  ' . str_pad($upstream['env_ep'], 24) . '= ' . ($endpoint ?: '(空)'));
        $output->writeln('  ' . str_pad($upstream['env_key'], 24) . '= ' . ($apiKey !== '' ? '已配置' : '未配置'));
        $output->writeln('  PEIYIN_VOICE_SPEAKER    = ' . ($speaker ?: '(空)'));
        $output->writeln('  PEIYIN_VOICE_RESOURCE_ID= ' . ($resourceId ?: '(空)'));

        if ($provider === 'sse_mock') {
            $notes[] = '当前是模拟上游（sse_mock），需要真实合成时把 PEIYIN_VOICE_PROVIDER 改为 doubao_v3';
        }
        // 无论当前是不是模拟模式，这里都按「真实联调需要什么」来判定，
        // 否则模拟态会把缺 api_key 说成「配置齐全」。
        $endpointIsLocal = $endpoint === ''
            || str_contains($endpoint, '127.0.0.1')
            || str_contains($endpoint, 'localhost');

        if ($apiKey === '') {
            $missing[] = $upstream['env_key'] . '（' . $upstream['label'] . ' 的 API Key）';
        }
        if ($speaker === '' || in_array($speaker, self::MOCK_PLACEHOLDERS, true)) {
            $missing[] = 'PEIYIN_VOICE_SPEAKER（实际已授权的 speaker id，不能沿用 mock 的 ' . ($speaker ?: '空') . '）';
        }
        if ($resourceId === '' || in_array($resourceId, self::MOCK_PLACEHOLDERS, true)) {
            $missing[] = 'PEIYIN_VOICE_RESOURCE_ID（须与音色训练版本匹配：复刻 2.0→seed-icl-2.0、合成 2.0→seed-tts-2.0；当前 ' . ($resourceId ?: '空') . '）';
        }
        if ($endpointIsLocal) {
            $missing[] = $upstream['env_ep'] . '（官方接入点 ' . $upstream['official'] . '）';
        }

        // ---- 私有存储 ----
        $output->writeln('');
        $output->writeln('私有存储');
        $output->writeln('  PEIYIN_STORAGE_DISK     = ' . $disk);
        $output->writeln('  PEIYIN_COS_BUCKET       = ' . (trim((string)($cos['bucket'] ?? '')) !== '' ? '已配置' : '未配置'));
        $output->writeln('  PEIYIN_COS_REGION       = ' . (trim((string)($cos['region'] ?? '')) ?: '(空)'));
        $output->writeln('  PEIYIN_COS_SECRET_ID    = ' . (trim((string)($cos['secret_id'] ?? '')) !== '' ? '已配置' : '未配置'));
        $output->writeln('  PEIYIN_COS_SECRET_KEY   = ' . (trim((string)($cos['secret_key'] ?? '')) !== '' ? '已配置' : '未配置'));

        if ($disk !== 'cos') {
            $notes[] = '当前用本地磁盘存储（local），真实联调要求改为 cos';
            $missing[] = 'PEIYIN_STORAGE_DISK=cos（含 COS 四项密钥配置）';
        } else {
            foreach (['bucket' => 'PEIYIN_COS_BUCKET', 'region' => 'PEIYIN_COS_REGION', 'secret_id' => 'PEIYIN_COS_SECRET_ID', 'secret_key' => 'PEIYIN_COS_SECRET_KEY'] as $k => $envName) {
                if (trim((string)($cos[$k] ?? '')) === '') {
                    $missing[] = $envName;
                }
            }
        }

        // ---- 开发工具 ----
        $output->writeln('');
        $output->writeln('开发工具');
        $output->writeln('  PEIYIN_DEV_TOOLS        = ' . ($devTools ? '开启（仅本机）' : '关闭'));
        if ($devTools && strtolower((string)env('APP_ENV', 'local')) === 'production') {
            $notes[] = '生产环境下 PEIYIN_DEV_TOOLS 必须为 false';
        }

        // ---- 短信登录：配置填写 ≠ 服务可用，两件事分开报 ----
        $this->auditSms($output, $notes);

        // ---- 鉴权取值自查（不联网、不输出密钥内容）----
        $this->auditAuth(
            $output,
            $upstream['env_key'],
            $isDoubao ? 'peiyin.doubao.api_key' : 'peiyin.tts.api_key',
            !$isDoubao
        );

        // ---- 结论 ----
        $output->writeln('');
        $voiceAvailable = Voices::isAvailable($voice);
        $output->writeln('音色对外可见：' . ($voiceAvailable ? '是' : '否（/v1/voices 会返回空列表）'));

        if ($notes) {
            $output->writeln('');
            $output->writeln('<comment>提示</comment>');
            foreach ($notes as $note) {
                $output->writeln('  - ' . $note);
            }
        }

        if ($missing) {
            $output->writeln('');
            $output->writeln('<error>仍缺字段（填在 backend/.env 后重跑本命令）</error>');
            foreach (array_unique($missing) as $item) {
                $output->writeln('  - ' . $item);
            }
            $output->writeln('');
            $output->writeln('结论：真实联调待完成');
            return 1;
        }

        $output->writeln('');
        $output->writeln('<info>结论：语音与存储配置齐全，可以切真实联调</info>');
        if (!Smsbao::configured()) {
            $output->writeln('<comment>短信登录不在此结论内：通道未配置（缺账号或凭据），真实短信登录待联调</comment>');
        } elseif (!$this->smsVerified) {
            $output->writeln('<comment>短信登录不在此结论内：配置已填写但未完成送达确认，真实短信登录待联调</comment>');
        }
        return 0;
    }
}
