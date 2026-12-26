<?php

/**
 * The server-owned list of NPC voice filters: fixed ffmpeg filter graphs chosen by ID, never by text.
 *
 * The 19 selectable filters and "none" come from catalogue version 3
 * (`lib/core/tts_filter_presets.php`, commit 5fe38b7). CHIM tunes combat and sneaking
 * and adds dragon.
 *
 * An NPC stores its choice as the ID in its core_npc.voicefilter column.
 * A missing or unknown stored value means "none", as in the original. Filter
 * text is only ever taken from this class: no request, metadata or import
 * field is read as a filter graph.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Audio;

use InvalidArgumentException;

final class VoiceFilterCatalog
{
    public const NONE = 'none';
    // Marks a reply's filter as drunk: slower and slurred speech, then the NPC's own filter (see drunk()).
    public const DRUNK_PREFIX = 'drunk+';
    // Raise when any filter graph below, or how VoiceFilter runs it, changes, so filtered audio is made again.
    public const REVISION = 2;
    // The HerikaServer catalogue version the filters were copied from.
    public const SOURCE_VERSION = 3;

    /** @var array<string, array{label: string, description: string, filters: list<string>}> */
    private const PRESETS = [
        'none' => [
            'label' => 'None (default)',
            'description' => 'No additional filter. Speech uses the voice engine output.',
            'filters' => [],
        ],
        'warm' => [
            'label' => 'Warm',
            'description' => 'Adds subtle warmth and presence while keeping volume even.',
            'filters' => [
                'highpass=f=70',
                'lowpass=f=15000',
                'equalizer=f=140:t=q:w=0.9:g=2.0',
                'equalizer=f=3000:t=q:w=1.0:g=1.0',
                'acompressor=threshold=-20dB:ratio=2:attack=10:release=120:makeup=1.5',
                'loudnorm=I=-16:TP=-1.5:LRA=8',
                'aresample=24000',
            ],
        ],
        'deep' => [
            'label' => 'Deep',
            'description' => 'Adds low-end weight and reduces harshness without changing speed.',
            'filters' => [
                'highpass=f=55',
                'lowpass=f=11500',
                'equalizer=f=100:t=q:w=0.8:g=3.0',
                'equalizer=f=250:t=q:w=1.0:g=-1.0',
                'equalizer=f=2200:t=q:w=1.0:g=-1.5',
                'acompressor=threshold=-20dB:ratio=3:attack=10:release=150:makeup=2',
                'loudnorm=I=-16:TP=-1.5:LRA=7',
                'aresample=24000',
            ],
        ],
        'ethereal' => [
            'label' => 'Ethereal',
            'description' => 'Adds airy presence with a soft, short double echo.',
            'filters' => [
                'highpass=f=120',
                'lowpass=f=12000',
                'equalizer=f=3500:t=q:w=1.0:g=1.5',
                'acompressor=threshold=-22dB:ratio=2:attack=12:release=180:makeup=1.5',
                'aecho=0.8:0.88:45|90:0.18|0.08',
                'loudnorm=I=-17:TP=-1.5:LRA=8',
                'aresample=24000',
            ],
        ],
        'sinister' => [
            'label' => 'Sinister',
            'description' => 'Darkens the voice and adds a restrained echo.',
            'filters' => [
                'highpass=f=60',
                'lowpass=f=9500',
                'equalizer=f=110:t=q:w=0.8:g=2.5',
                'equalizer=f=1800:t=q:w=1.0:g=-2.0',
                'equalizer=f=4200:t=q:w=1.1:g=1.0',
                'acompressor=threshold=-20dB:ratio=2.8:attack=10:release=160:makeup=2',
                'aecho=1.0:0.90:65:0.12',
                'loudnorm=I=-16:TP=-1.5:LRA=7',
                'aresample=24000',
            ],
        ],
        'automaton' => [
            'label' => 'Automaton',
            'description' => 'Adds a band-limited mechanical tone with light digital texture.',
            'filters' => [
                'highpass=f=240',
                'lowpass=f=3800',
                'equalizer=f=1200:t=q:w=0.8:g=3.0',
                'acompressor=threshold=-24dB:ratio=4:attack=5:release=90:makeup=2',
                'acrusher=bits=12:mix=0.18:mode=log',
                'aecho=1.0:0.85:28:0.08',
                'loudnorm=I=-16:TP=-1.5:LRA=6',
                'aresample=24000',
            ],
        ],
        'radio' => [
            'label' => 'Radio',
            'description' => 'Creates a compressed communications tone with light digital grit.',
            'filters' => [
                'highpass=f=300',
                'lowpass=f=3400',
                'equalizer=f=1300:t=q:w=0.9:g=3',
                'acompressor=threshold=-24dB:ratio=4:attack=4:release=80:makeup=2',
                'acrusher=bits=13:mix=0.10:mode=log:samples=2',
                'loudnorm=I=-16:TP=-1.5:LRA=6',
                'aresample=24000',
            ],
        ],
        'haunted' => [
            'label' => 'Haunted',
            'description' => 'Darkens the voice with slow movement and a lingering double echo.',
            'filters' => [
                'highpass=f=90',
                'lowpass=f=10000',
                'equalizer=f=1800:t=q:w=1.0:g=-1.5',
                'aphaser=in_gain=0.65:out_gain=0.75:delay=3:decay=0.35:speed=0.35:type=sinusoidal',
                'aecho=0.85:0.88:95|190:0.16|0.07',
                'acompressor=threshold=-22dB:ratio=2.5:attack=10:release=160:makeup=1.5',
                'loudnorm=I=-17:TP=-1.5:LRA=8',
                'aresample=24000',
            ],
        ],
        'cavernous' => [
            'label' => 'Cavernous',
            'description' => 'Adds body and a pair of long, spacious echoes.',
            'filters' => [
                'highpass=f=75',
                'lowpass=f=11500',
                'equalizer=f=220:t=q:w=0.9:g=1.0',
                'acompressor=threshold=-22dB:ratio=2.5:attack=10:release=180:makeup=1.5',
                'aecho=0.80:0.82:180|360:0.20|0.09',
                'loudnorm=I=-17:TP=-1.5:LRA=9',
                'aresample=24000',
            ],
        ],
        'underwater' => [
            'label' => 'Underwater',
            'description' => 'Heavily muffles the voice and adds slow, fluid movement.',
            'filters' => [
                'highpass=f=45',
                'lowpass=f=1500',
                'equalizer=f=280:t=q:w=0.8:g=3.0',
                'flanger=delay=2.5:depth=1.5:regen=5:width=22:speed=0.25:shape=sinusoidal:interp=quadratic',
                'acompressor=threshold=-22dB:ratio=3:attack=12:release=180:makeup=2',
                'loudnorm=I=-17:TP=-1.5:LRA=7',
                'aresample=24000',
            ],
        ],
        'quick' => [
            'label' => 'Quick',
            'description' => 'Speeds up delivery slightly while preserving the original voice.',
            'filters' => [
                'highpass=f=70',
                'lowpass=f=15000',
                'atempo=1.12',
                'acompressor=threshold=-20dB:ratio=2:attack=8:release=100:makeup=1.5',
                'loudnorm=I=-16:TP=-1.5:LRA=8',
                'aresample=24000',
            ],
        ],
        'drawling' => [
            'label' => 'Drawling',
            'description' => 'Slows delivery slightly and adds a touch of warmth.',
            'filters' => [
                'highpass=f=65',
                'lowpass=f=14500',
                'equalizer=f=140:t=q:w=0.9:g=1.0',
                'atempo=0.88',
                'acompressor=threshold=-20dB:ratio=2:attack=10:release=140:makeup=1.5',
                'loudnorm=I=-16:TP=-1.5:LRA=8',
                'aresample=24000',
            ],
        ],
        'measured' => [
            'label' => 'Measured',
            'description' => 'Makes delivery a little slower, steadier, and more even.',
            'filters' => [
                'highpass=f=75',
                'lowpass=f=14500',
                'equalizer=f=2800:t=q:w=1.0:g=0.8',
                'atempo=0.95',
                'acompressor=threshold=-21dB:ratio=2.4:attack=12:release=150:makeup=1.5',
                'loudnorm=I=-16:TP=-1.5:LRA=7',
                'aresample=24000',
            ],
        ],
        'soft_spoken' => [
            'label' => 'Soft-Spoken',
            'description' => 'Softens harsh edges and lowers the voice slightly without changing its character.',
            'filters' => [
                'highpass=f=85',
                'lowpass=f=12000',
                'equalizer=f=3200:t=q:w=1.0:g=-1.2',
                'acompressor=threshold=-24dB:ratio=1.8:attack=18:release=180:makeup=1',
                'loudnorm=I=-19:TP=-2:LRA=9',
                'aresample=24000',
            ],
        ],
        'crisp' => [
            'label' => 'Crisp',
            'description' => 'Adds mild clarity and presence for cleaner everyday speech.',
            'filters' => [
                'highpass=f=85',
                'lowpass=f=15500',
                'equalizer=f=300:t=q:w=1.0:g=-1.0',
                'equalizer=f=3400:t=q:w=0.9:g=2.0',
                'acompressor=threshold=-21dB:ratio=2:attack=8:release=110:makeup=1.2',
                'loudnorm=I=-16:TP=-1.5:LRA=8',
                'aresample=24000',
            ],
        ],
        'commanding' => [
            'label' => 'Commanding',
            'description' => 'Adds restrained weight and firmness while keeping the voice natural.',
            'filters' => [
                'highpass=f=60',
                'lowpass=f=13500',
                'equalizer=f=120:t=q:w=0.8:g=1.8',
                'equalizer=f=2600:t=q:w=1.0:g=1.0',
                'acompressor=threshold=-22dB:ratio=3:attack=8:release=130:makeup=2',
                'loudnorm=I=-16:TP=-1.5:LRA=6',
                'aresample=24000',
            ],
        ],
        'werewolf' => [
            'label' => 'Werewolf',
            'description' => 'Lowers pitch with a rough, growling texture while preserving speaking speed.',
            'filters' => [
                'aresample=24000',
                'asetrate=17280',
                'aresample=24000',
                'atempo=1.388889',
                'highpass=f=55',
                'lowpass=f=6500',
                'equalizer=f=160:t=q:w=0.9:g=4',
                'tremolo=f=32:d=0.25',
                'asoftclip=type=tanh:threshold=0.35:output=0.8',
                'loudnorm=I=-16:TP=-2:LRA=7',
                'aresample=24000',
                'alimiter=limit=0.89:level=false',
            ],
        ],
        'vampire_lord' => [
            'label' => 'Vampire Lord',
            'description' => 'Lowers pitch and adds a spectral double voice with a short echo.',
            'filters' => [
                'aresample=24000',
                'asetrate=20160',
                'aresample=24000',
                'atempo=1.190476',
                'highpass=f=70',
                'lowpass=f=8500',
                'chorus=0.6:0.8:45:0.35:0.4:2',
                'aecho=0.8:0.8:95:0.25',
                'loudnorm=I=-17:TP=-2:LRA=7',
                'aresample=24000',
                'alimiter=limit=0.89:level=false',
            ],
        ],
        // One graph: the voice lowered, with a slow phaser, a chorus and a quiet undertone an octave below, then a rumble
        // and a breathing growl made from noise that follow the voice's loudness, so they swell with each word and fall
        // silent in pauses.
        'dragon' => [
            'label' => 'Dragon',
            'description' => 'Lowers the voice with a chorus and a doubled undertone, plus a soft rumble and breathing that follow the words.',
            'filters' => [
                'aresample=44100,aformat=channel_layouts=mono,apad=pad_dur=0.30,asplit=2[dry][low];[dry]rubberband=pitch=0.79370:formant=shifted:pitchq=quality,aphaser=in_gain=0.7:out_gain=0.9:delay=3:decay=0.25:speed=0.35:type=t,chorus=0.7:0.9:45|65:0.25|0.18:0.25|0.35:1.5|1.2[main];[low]rubberband=pitch=0.39685:formant=shifted:pitchq=quality,lowpass=f=170,volume=0.22[under];[main][under]amix=inputs=2:normalize=0,equalizer=f=3500:width_type=o:w=1.6:g=3,bass=g=2:f=90,asplit=3[voice][key1][key2];[key1]aeval=\'st(0,ld(0)+(abs(val(0))-ld(0))*if(gt(abs(val(0)),ld(0)),0.000906618,0.000103066));st(1,ld(1)+(ld(0)-ld(1))*if(gt(ld(0),ld(1)),0.000377858,0.000005669));12.000*ld(1)*pow(min(ld(0)/max(ld(1),0.0001),1.25),1.3)\':c=same[gain1];[key2]aeval=\'st(0,ld(0)+(abs(val(0))-ld(0))*if(gt(abs(val(0)),ld(0)),0.000906618,0.000103066));st(1,ld(1)+(ld(0)-ld(1))*if(gt(ld(0),ld(1)),0.000377858,0.000005669));2.500*ld(1)*pow(min(ld(0)/max(ld(1),0.0001),1.25),1.1)\':c=same[gain2];anoisesrc=color=brown:sample_rate=44100:amplitude=1:seed=7,highpass=f=22,lowpass=f=95,lowpass=f=95,tremolo=f=5.6:d=0.30,tremolo=f=0.3:d=0.30[bed1];anoisesrc=color=brown:sample_rate=44100:amplitude=1:seed=11,highpass=f=38,highpass=f=38,equalizer=f=50:width_type=o:w=0.8:g=8,lowpass=f=6500,tremolo=f=1.4:d=0.35,tremolo=f=2.2:d=0.20[bed2];[bed1][gain1]amultiply[rumble];[bed2][gain2]amultiply[growl];[voice][rumble][growl]amix=inputs=3:duration=first:normalize=0,loudnorm=I=-16:TP=-2:LRA=7,aresample=24000,alimiter=limit=0.89:level=false',
            ],
        ],
        'combat' => [
            'label' => 'Combat',
            'description' => 'Faster, brighter and more forceful speech with tightly controlled peaks.',
            'filters' => [
                'highpass=f=95',
                'equalizer=f=1850:t=q:w=0.8:g=6',
                'acompressor=threshold=-26dB:ratio=6:attack=2:release=55:makeup=3',
                'atempo=1.11',
                'loudnorm=I=-13:TP=-2:LRA=5',
                'aresample=24000',
                'alimiter=limit=0.89:level=false',
            ],
        ],
        'sneaking' => [
            'label' => 'Sneaking',
            'description' => 'Quieter speech with less vocal weight and clearer consonants.',
            'filters' => [
                'highpass=f=260',
                'lowpass=f=8000',
                'equalizer=f=600:t=q:w=0.8:g=-4',
                'acompressor=threshold=-30dB:ratio=2:attack=5:release=80:makeup=1',
                'atempo=0.975',
                'loudnorm=I=-27:TP=-8:LRA=5',
                'aresample=24000',
                'alimiter=limit=0.4:level=false',
            ],
        ],
    ];

    // Slower speech with a slow pitch drift and volume sway, run in front of the NPC's own filter.
    private const DRUNK_FILTERS = [
        'aresample=24000',
        'atempo=0.9',
        'vibrato=f=1.6:d=0.11',
        'tremolo=f=2.4:d=0.05',
    ];

    /**
     * Returns the reply filter that makes a drunk NPC's speech slower and slurred before its own filter $id.
     *
     * The result is never stored and never offered to an editor; graph() reads it.
     *
     * @throws InvalidArgumentException When $id is not a filter ID.
     */
    public static function drunk(string $id): string
    {
        self::preset($id);

        return self::DRUNK_PREFIX . $id;
    }

    /**
     * Returns every filter ID, "none" first.
     *
     * @return list<string>
     */
    public static function ids(): array
    {
        return array_keys(self::PRESETS);
    }

    /**
     * Returns the choices an editor may offer, in catalogue order, without their filter graphs.
     *
     * @return list<array{id: string, label: string, description: string}>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::PRESETS as $id => $preset) {
            $options[] = ['id' => $id, 'label' => $preset['label'], 'description' => $preset['description']];
        }

        return $options;
    }

    /**
     * Returns whether the value is exactly one of the filter IDs.
     */
    public static function isKnown(string $id): bool
    {
        return isset(self::PRESETS[$id]);
    }

    /**
     * Turns a stored value into a filter ID, giving "none" for anything that is not one.
     *
     * As in the original, surrounding spaces and letter case are ignored.
     */
    public static function normalize(mixed $value): string
    {
        if (!is_string($value)) {
            return self::NONE;
        }
        $id = strtolower(trim($value));

        return isset(self::PRESETS[$id]) ? $id : self::NONE;
    }

    /**
     * Returns a filter's display name.
     *
     * @throws InvalidArgumentException When the ID is not a filter ID.
     */
    public static function label(string $id): string
    {
        return self::preset($id)['label'];
    }

    /**
     * Returns a filter's ffmpeg filter graph, empty for "none".
     *
     * @throws InvalidArgumentException When the ID is not a filter ID.
     */
    public static function graph(string $id): string
    {
        if (str_starts_with($id, self::DRUNK_PREFIX)) {
            return implode(',', [...self::DRUNK_FILTERS, ...self::preset(substr($id, strlen(self::DRUNK_PREFIX)))['filters']]);
        }

        return implode(',', self::preset($id)['filters']);
    }

    /**
     * Returns the catalogue entry for an ID.
     *
     * @return array{label: string, description: string, filters: list<string>}
     * @throws InvalidArgumentException
     */
    private static function preset(string $id): array
    {
        if (!isset(self::PRESETS[$id])) {
            throw new InvalidArgumentException('Unknown voice filter; use one of: ' . implode(', ', self::ids()) . '.');
        }

        return self::PRESETS[$id];
    }
}
