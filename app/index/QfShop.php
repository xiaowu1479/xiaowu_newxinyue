<?php

declare(strict_types=1);

namespace app\index;

use think\App;
use think\facade\View;
use EasyWeChat\Factory;
use app\model\Conf as ConfModel;
use app\model\User as UserModel;

/**
 * 控制器基础类
 */
#[\AllowDynamicProperties]
abstract class QfShop
{
    protected const FRONTEND_TEMPLATE_MAP = [
        'classic' => 'news',
        'simple' => 'simple',
    ];

    /**
     * 应用实例
     * @var \think\App
     */
    protected $app;

    /**
     * 构造方法
     * @access public
     * @param  App  $app  应用对象
     */
    public function __construct(App $app)
    {
        $this->app     = $app;
        $this->request = $this->app->request;
        // 控制器初始化
        $this->initialize();
    }

    // 初始化
    protected function initialize()
    {
        $this->confModel = new ConfModel();

        $configs = $this->confModel->select()->toArray();
        $c = array_column($configs, 'conf_value', 'conf_key');
        config($c, 'qfshop');

        // 联系方式：优先使用自定义链接，其次使用群二维码；两者都没有时前台隐藏「联系我们」入口
        $contactUrl = trim((string) ($c['contact_url'] ?? ''));
        $contactQrcode = trim((string) ($c['qcode'] ?? ''));

        // 版本号统一从根目录 VERSION 读取，避免各页面模板里硬编码导致显示不一致
        $version = trim((string) @file_get_contents($this->app->getRootPath() . 'VERSION'));
        $versionParts = explode('.', $version);
        $displayVersion = count($versionParts) >= 2 ? $versionParts[0] . '.' . $versionParts[1] : $version;

        View::assign([
            'contact_url'     => $contactUrl,
            'contact_enabled' => $contactUrl !== '' || $contactQrcode !== '',
            'app_version'     => $displayVersion !== '' ? $displayVersion : '2.1',
        ]);
    }

    protected function getFrontendTemplateKey(): string
    {
        $template = (string) config('qfshop.frontend_template', 'simple');

        if (!isset(self::FRONTEND_TEMPLATE_MAP[$template])) {
            return 'simple';
        }

        return $template;
    }

    protected function getFrontendTemplateDirectory(): string
    {
        return self::FRONTEND_TEMPLATE_MAP[$this->getFrontendTemplateKey()];
    }

    protected function fetchFrontendView(string $view): string
    {
        $view = ltrim($view, '/');
        return '/' . $this->getFrontendTemplateDirectory() . '/' . $view;
    }

    /**
     * 判断当前前台模板是否存在某个页面，避免模板缺文件时直接 500
     */
    protected function frontendViewExists(string $view): bool
    {
        $view = ltrim($view, '/');
        $file = $this->app->getRootPath() . 'public/views/index/'
            . $this->getFrontendTemplateDirectory() . '/' . $view . '.html';

        return is_file($file);
    }
}
