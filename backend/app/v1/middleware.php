<?php
// 配音盒子用户端 API 应用中间件（/v1/*）
return [
    \app\v1\middleware\Cors::class,
    \app\v1\middleware\Identity::class,
];
