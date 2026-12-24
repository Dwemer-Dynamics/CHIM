<?php

/** Prepare short, optional voice clips for the members of an authorized group order. */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\Entities\System\Npc;
use Chim\Drivers\Tts\Audio\VoiceFilter;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\Logger;
use Chim\Managers\CharacterManager\PendingNpcAudio;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Managers\CharacterManager\PronunciationSpeaker;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\ActorOverrides;
use Closure;
use Throwable;

final class GroupAcknowledgements {
    /** Prepare optional voices outside the publication lock. No clip can add or remove an order. */
    public static function start(array $orders, int $lead, string $language, string $requestId, Closure $cancel): array {
        // Each follower uses their own voice. The lead already has a spoken reply.
        $phrases = [
            'en' => 'Understood.', 'de' => 'Verstanden.', 'es' => 'Entendido.', 'fr' => 'Compris.',
            'ja' => '了解。', 'it' => 'Ricevuto.', 'pt' => 'Entendido.', 'pl' => 'Rozumiem.',
            'ru' => 'Понятно.', 'zh' => '明白。', 'ko' => '알겠습니다.',
        ];
        // All optional uploads share a short budget. An unavailable host cannot consume a full timeout per follower.
        $deadline = hrtime(true) + 100_000_000;
        $jobs = [];
        $muted = ActorOverrides::silenced(array_column($orders, 'id'));
        $config = new ConfigManager();
        foreach ($orders as $index => $order) {
            $id = $order['id'];
            if ($id === $lead || in_array($id, $muted, true)) {
                continue;
            }
            if (hrtime(true) >= $deadline || $cancel()) {
                break;
            }
            try {
                $connector = NpcVoice::connectorId($id);
                $voiceId = Npc::findVoiceId($id);
                if (!$connector || !is_string($voiceId) || trim($voiceId) === '') {
                    continue;
                }
                $lang = NpcVoice::replyLanguage($config, $id, $connector);
                if ($lang === 'auto') {
                    $lang = strtolower(substr($language, 0, 2)) ?: 'en';
                }
                if (!isset($phrases[$lang])) {
                    continue;
                }
                // Only use an existing voice. Account setup and fallback discovery belong to normal dialogue.
                $tts = TTSWrapper::fromConnectorId($connector);
                $voice = $tts->resolveVoiceId($voiceId);
                if ($voice === '') {
                    continue;
                }
                $filterId = Npc::findVoiceFilter($id);
                $filter = $filterId === VoiceFilterCatalog::NONE ? null : new VoiceFilter(new AudioCache(AudioCache::getDefaultDirectory()));
                $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
                if ($remaining <= 0) {
                    break;
                }
                $request = new TTSRequest(
                    text: $phrases[$lang],
                    cacheKey: hash('sha256', implode('|', [$phrases[$lang], $order['name'], $connector, $voice])) . '.wav',
                    voiceId: $voice,
                    language: $lang,
                    connectTimeout: $remaining,
                );
                $job = $tts->open($request, scope: PronunciationSpeaker::fromVerifiedSpeaker($order['rid'], $id));
                $jobs[$index] = [new PendingNpcAudio($tts, $job, $filter, $filterId, $requestId), $phrases[$lang]];
            } catch (Throwable $error) {
                Logger::log(Logger::DEBUG, 'GroupOrders', 'Voice unavailable: ' . $error::class);
            }
        }

        return $jobs;
    }

    /** Collect only ready clips. Unfinished jobs close when dropped, without holding up the lead line. */
    public static function collect(array $orders, array $jobs): array {
        foreach ($jobs as $index => [$job, $text]) {
            try {
                if (isset($orders[$index]) && $job->isReady()) {
                    $orders[$index]['acknowledgement'] = ['text' => $text, 'file' => $job->finish()['cache_key']];
                }
            } catch (Throwable $error) {
                Logger::log(Logger::DEBUG, 'GroupOrders', 'Voice skipped: ' . $error::class);
            }
        }

        return $orders;
    }
}
