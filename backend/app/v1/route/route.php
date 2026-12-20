<?php
// 用户端 API 路由（应用 v1）。多应用模式下这里的规则相对本应用生效。
// route_complete_match 默认 false，必须显式 completeMatch，否则 'works' 会吞掉 'works/:id'。
use think\facade\Route;

Route::get('config', 'Config/index')->completeMatch();
Route::get('voices', 'Voices/index')->completeMatch();
Route::get('voice-tags', 'Voices/tags')->completeMatch();
// 旧客户端兼容别名：形状同 voice-tags，但 id 含义不同（旧=分类，新=标签），不排期删除
Route::get('voice-categories', 'Voices/categories')->completeMatch();
Route::get('me', 'Me/index')->completeMatch();

// S2：手机号登录与权益
Route::get('auth/captcha', 'Auth/captcha')->completeMatch();
Route::post('auth/sms', 'Auth/sms')->completeMatch();
Route::post('auth/login', 'Auth/login')->completeMatch();
Route::post('auth/logout', 'Auth/logout')->completeMatch();
Route::get('grants', 'Grants/index')->completeMatch();
Route::post('redemptions', 'Redemptions/create')->completeMatch();

// 邀请奖励（V1.0）
// index/bind 需登录；landing 必须允许游客访问——落地页要在注册前先把邀请来源存下来。
Route::get('invitations', 'Invitations/index')->completeMatch();
Route::get('invitations/landing', 'Invitations/landing')->completeMatch();
Route::post('invitations/bind', 'Invitations/bind')->completeMatch();

Route::post('generations', 'Generations/create')->completeMatch();
Route::get('works', 'Works/index')->completeMatch();
Route::get('works/:id', 'Works/read')->pattern(['id' => '\d+'])->completeMatch();
Route::post('works/:id/download', 'Works/download')->pattern(['id' => '\d+'])->completeMatch();
Route::get('files/:id', 'Files/index')->pattern(['id' => '\d+'])->completeMatch();

// 背景音乐：曲库与试听不需要登录（选择面板打开即拉），上传与「我的素材」需要登录
Route::get('music/library', 'Music/library')->completeMatch();
Route::get('music/mine', 'Music/mine')->completeMatch();
Route::post('music/upload', 'Music/upload')->completeMatch();
Route::get('music/preview', 'Music/preview')->completeMatch();
Route::get('music/upload-preview', 'Music/uploadPreview')->completeMatch();

// S3：会员购买与订单
Route::post('checkout/quote', 'Checkout/quote')->completeMatch();
Route::post('checkout', 'Checkout/create')->completeMatch();
Route::get('orders', 'Orders/index')->completeMatch();
Route::get('orders/:orderNo', 'Orders/detail')->pattern(['orderNo' => '[A-Za-z0-9]+'])->completeMatch();
Route::post('orders/:orderNo/query', 'Orders/query')->pattern(['orderNo' => '[A-Za-z0-9]+'])->completeMatch();
// 支付发起：重新获取收款材料（易支付协议的码只在建单响应有效，重新获取=新建一次尝试）
Route::post('orders/:orderNo/pay', 'Orders/repay')->pattern(['orderNo' => '[A-Za-z0-9]+'])->completeMatch();

// 渠道异步通知：平台用 GET 请求 notify_url，但部分场景会以表单 POST 提交，两种都要收。
// 响应体必须是纯文本 success（见 PayNotify 注释），不能走统一 JSON 包装。
Route::rule('pay/notify/:channel', 'PayNotify/index')
    ->method('GET|POST')
    ->pattern(['channel' => '[a-z\-]+'])
    ->completeMatch();
