<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class TrafficFetchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $data;
    protected $server;
    protected $protocol;
    protected $timestamp;
    public $tries = 3;
    public $backoff = 5;
    public $timeout = 20;

    public function __construct(array $server, array $data, $protocol, int $timestamp)
    {
        $this->onQueue('traffic_fetch');
        $this->server = $server;
        $this->data = $data;
        $this->protocol = $protocol;
        $this->timestamp = $timestamp;
    }

    public function handle(): void
    {
        DB::transaction(function () {
            foreach ($this->data as $uid => $v) {
                User::where('id', $uid)
                    ->incrementEach(
                        [
                            'u' => $v[0] * $this->server['rate'],
                            'd' => $v[1] * $this->server['rate'],
                        ],
                        ['t' => time()]
                    );
            }

            // 同步累计节点总流量。与用户增量放在同一事务中，失败重试时不会
            // 出现用户已入账、节点额度却未扣减（或相反）的半提交状态。
            $totalU = 0;
            $totalD = 0;
            foreach ($this->data as $v) {
                $totalU += $v[0];
                $totalD += $v[1];
            }
            \App\Models\Server::where('id', $this->server['id'])->incrementEach([
                'u' => $totalU * $this->server['rate'],
                'd' => $totalD * $this->server['rate'],
            ]);
        });
    }
}
