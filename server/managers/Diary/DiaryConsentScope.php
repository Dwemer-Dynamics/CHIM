<?php

/**
 * Names the kind of automatic diary an author writes, and the consent it needs.
 *
 * party_wait follows ConfigManager::DIARY_AUTO_WAIT; nearby_wait and nearby_sleep follow DIARY_AUTO_NEARBY;
 * all three also need DIARY_AUTO_ENABLED (WaitDiaries::settingConsent()). Each scope has its own consent digest.
 */
declare(strict_types=1);

namespace Chim\Managers\Diary;

enum DiaryConsentScope: string
{
    case PartyWait = 'party_wait';
    case NearbyWait = 'nearby_wait';
    case NearbySleep = 'nearby_sleep';
}
