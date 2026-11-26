<?php

namespace app\admin\controller;

use think\App;
use app\admin\QfShop;
use app\model\Source as SourceModel;

/**
 * 开放接口检测（供论坛 / 第三方对接使用）
 * 页面地址：/qfadmin/conf/base 底部的“开放接口检测”卡片
 */
class OpenApi extends QfShop
{
    public function __construct(App $app)
    {
        parent::__construct($app);
        $this->model = new SourceModel();
    }

    /**
     * 返回开放接口配置与最近转存状态
     */
    public function status()
    {
        $error = $this->access();
        if ($error) {
            return $error;
        }

        $sourceModel = new SourceModel();
        $tempWhere = [
            ['is_time', '=', 1],
            ['status', '=', 1],
            ['is_delete', '=', 0],
        ];

        $tempTotal = $sourceModel->where($tempWhere)->count();
        $tempRecent = $sourceModel->where($tempWhere)->where('update_time', '>', time() - 86400)->count();

        $pans = [];
        $panList = [
            0 => '夸克网盘',
            1 => '阿里云盘',
            2 => '百度网盘',
            3 => 'UC网盘',
            4 => '迅雷网盘',
            10 => '光鸭网盘',
        ];
        foreach ($panList as $isType => $name) {
            $pans[] = [
                'id' => $isType,
                'name' => $name,
                'configured' => hasPanAccount($isType),
            ];
        }

        return jok('获取成功', [
            'enabled' => (string) config('qfshop.open_api_enabled') === '1',
            'api_key_set' => (string) config('qfshop.api_key') !== '',
            'pans' => $pans,
            'temp_total' => $tempTotal,
            'temp_recent' => $tempRecent,
            'stats' => open_api_stats_read(),
            'server_time' => time(),
        ]);
    }
}
