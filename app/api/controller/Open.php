<?php

namespace app\api\controller;

use think\App;
use think\facade\Cache;
use app\api\QfShop;
use app\model\Source as SourceModel;

class Open extends QfShop
{
    /**
     * 开放接口：转存指定网盘分享链接
     * 临时资源（expired_type=2）会优先复用 30 分钟内已转存的结果，
     * 避免同一链接被反复转存、浪费网盘容量。
     */
    public function transfer()
    {
        // 开放接口开关：未开启时直接 404，避免暴露接口
        if ((string) Config('qfshop.open_api_enabled') !== '1') {
            return json(['code' => 404, 'message' => '接口未开放'], 404);
        }

        // 密钥为空时拒绝，避免“空配置 = 不校验”
        $apiKey = (string) Config('qfshop.api_key');
        if ($apiKey === '') {
            return json(['code' => 503, 'message' => '接口未配置密钥'], 503);
        }

        // 优先从请求头读取，兼容旧的 api_key 参数
        $givenKey = (string) request()->header('x-api-key', '');
        if ($givenKey === '') {
            $givenKey = (string) input('api_key', '');
        }

        if ($givenKey === '' || !hash_equals($apiKey, $givenKey)) {
            return json(['code' => 401, 'message' => 'api_key错误'], 401);
        }

        $urlData = [
            'expired_type' => input('expired_type') ?? 1,  // 1正式资源 2临时资源
            'url' => input('url') ?? '',
            'code' => input('code') ?? '',
            'isType' => input('isType') ?? 0,
        ];
        if (empty($urlData['url'])) {
            return jerr('资源地址不能为空');
        }

        $isTemp = (int) $urlData['expired_type'] === 2;
        $sourceModel = new SourceModel();

        // 临时资源：直接复用已有结果（同时刷新 update_time，延长 30 分钟清理时间）
        if ($isTemp) {
            $cached = $this->findTempSource($sourceModel, $urlData['url']);
            if (!empty($cached)) {
                return jok('获取成功', $this->formatSource($cached));
            }
        }

        // 同一链接加锁，避免并发重复转存
        $lockKey = 'open_transfer_' . md5($urlData['url']);
        if (Cache::has($lockKey)) {
            // 已有请求在处理，最多等待 20 秒取结果
            $deadline = time() + 20;
            while (Cache::has($lockKey) && time() < $deadline) {
                usleep(500000);
                $cached = $this->findTempSource($sourceModel, $urlData['url']);
                if (!empty($cached)) {
                    return jok('获取成功', $this->formatSource($cached));
                }
            }
            $cached = $this->findTempSource($sourceModel, $urlData['url']);
            if (!empty($cached)) {
                return jok('获取成功', $this->formatSource($cached));
            }
            return jerr('同一资源正在转存，请稍后重试', 429);
        }

        Cache::set($lockKey, 1, 60);

        $transfer = new \netdisk\Transfer();
        $res = $transfer->transfer($urlData);

        if ($res['code'] !== 200) {
            // jerr 会直接结束请求（不执行 finally），这里手动解锁
            Cache::delete($lockKey);
            open_api_stats_record(false, (string) ($res['message'] ?? '转存失败'), (string) $urlData['url']);
            return jerr($res['message']);
        }

        $data = $res['data'];

        // 临时资源必须入库，否则 30 分钟后无法清理网盘文件
        $isSave = input('isSave') ?? 0;
        if ($isSave == 1 || $isTemp) {
            $shareUrl = (string) ($data['share_url'] ?? '');
            $now = time();
            $sourceModel->insertGetId([
                'title' => (string) ($data['title'] ?? ''),
                'url' => $shareUrl,
                'content' => (string) $urlData['url'],
                'is_type' => determineIsType($shareUrl),
                'code' => $data['code'] ?? $urlData['code'] ?? '',
                'is_time' => $isTemp ? 1 : 0,
                'update_time' => $now,
                'create_time' => $now,
                'fid' => is_array($data['fid'] ?? '') ? json_encode($data['fid']) : ($data['fid'] ?? ''),
            ]);
        }

        Cache::delete($lockKey);
        open_api_stats_record(true, '', (string) $urlData['url']);
        return jok('获取成功', $data);
    }

    /**
     * 查找 30 分钟内已转存的临时资源，并刷新 update_time
     */
    private function findTempSource(SourceModel $sourceModel, string $url)
    {
        $row = $sourceModel->where([
            ['content', '=', $url],
            ['is_time', '=', 1],
            ['status', '=', 1],
            ['is_delete', '=', 0],
            // 只复用 30 分钟内的记录：记录虽由定时任务清理，但任务若停摆，
            // 网盘文件其实早已被删，这里再返回旧记录就是一条死链。
            ['update_time', '>=', time() - 1800],
        ])->field('source_id,title,url,code,fid,is_type')->order('source_id', 'desc')->find();

        if (empty($row)) {
            return null;
        }

        $sourceModel->where('source_id', $row['source_id'])->update(['update_time' => time()]);
        return $row->toArray();
    }

    /**
     * 统一已有缓存资源的返回结构，与 Transfer::transfer 保持一致
     */
    private function formatSource(array $row): array
    {
        return [
            'title' => $row['title'] ?? '',
            'share_url' => $row['url'] ?? '',
            'code' => $row['code'] ?? '',
            'fid' => $row['fid'] ?? '',
            // 与真实转存返回对齐：缓存命中方也拿得到网盘类型，
            // 否则后续消费方读 is_type 会踩空
            'is_type' => isset($row['is_type']) ? (int) $row['is_type'] : determineIsType((string) ($row['url'] ?? '')),
        ];
    }
}
