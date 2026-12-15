=== BE Opt-in Compliance ===
Contributors: BE
Requires at least: 5.9
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later

Cookie Opt-in 合规弹窗、严格第三方资源拦截、同意记录审计与邮件订阅 Opt-in 记录。

== 安装 ==

1. 将插件目录上传至 /wp-content/plugins/be-opt-in
2. WordPress 后台启用 BE Opt-in Compliance
3. 进入 Opt-in 合规设置 完成配置

插件启用后会自动创建审计表 {prefix}optin_consent_log，无需手动执行 SQL。

== 邮件表单集成 ==

插件提供两个短代码：

[beoptin_consent_checkbox]
[beoptin_email_subscribe_checkbox]

常见联系表单会自动注入勾选框。如果主题已输出同名 consent 字段，会自动跳过。

表单处理函数中可调用：

beoptin_log_email_consent( $email, true, array( 'marketing' ), 'custom_form' );

退订链接生成：

beoptin_get_unsubscribe_url( $log_id, $email );

== GitHub Release 更新通道 ==

插件默认从 GitHub Releases 检查更新。请在 wp-config.php 中把仓库改为你的新仓库：

define( 'BE_OPTIN_UPDATE_REPO', '你的用户名/你的仓库名' );

私有仓库可增加：

define( 'BE_OPTIN_UPDATE_TOKEN', '你的 GitHub Token' );

也可用过滤器：

add_filter( 'beoptin_update_repo', function () { return 'owner/repo'; } );

发布新版本时：
1. 新建 GitHub Release
2. Tag 使用版本号，例如 1.0.1 或 v1.0.1
3. 如有必要上传 ZIP 附件；未上传时使用 GitHub 源码归档
4. WordPress 后台 插件 页面会显示更新提示

源码归档解压目录会被自动重命名为 be-opt-in。
