<?php
declare (strict_types=1);

namespace app\common\service\peiyin;

/**
 * 业务异常：带稳定的机器码与 HTTP 状态，供用户端 API 统一输出。
 *
 * $message 是给用户看的话术，不得包含 HTTP 状态码、上游原文、密钥等内部诊断信息。
 * $detail 只进日志，用于排查；不要在 API 输出里返回它。
 */
class PeiyinException extends \Exception
{
    /**
     * @param array $data 可以安全返回给前端的结构化附加信息（如图形码核销状态）；
     *                    不得放内部诊断、密钥、上游原文——那些只能进 $detail。
     */
    public function __construct(
        public readonly string $bizCode,
        string $message,
        public readonly int $status = 400,
        public readonly string $detail = '',
        public readonly array $data = []
    ) {
        parent::__construct($message, 0);
    }

    public function withDetail(string $detail): self
    {
        return new self($this->bizCode, $this->getMessage(), $this->status, $detail, $this->data);
    }

    /** 附带可公开的结构化信息（用于让前端知道该不该换图形码） */
    public function withData(array $data): self
    {
        return new self($this->bizCode, $this->getMessage(), $this->status, $this->detail, $data);
    }
}
