<?php

/** Fill missing profile fields for an existing Item NPC, once. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Managers\CharacterManager\BiographyGenerationRefused;
use Chim\Managers\CharacterManager\BiographyGenerator;

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../vendor/autoload.php';

$id = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id || $argc > 3) {
    fwrite(STDERR, "Usage: php bin/object-profile.php character_id [description]\n");
    exit(1);
}
Database::boot();
if (!Npc::isObject($id)) {
    fwrite(STDERR, "No Item NPC with that character ID.\n");
    exit(1);
}
try {
    (new BiographyGenerator())->generate($id, objectDescription: $argv[2] ?? null);
    echo "Filled missing object profile fields.\n";
} catch (BiographyGenerationRefused $error) {
    if ($error->reason !== BiographyGenerationRefused::HAS_BIOGRAPHY) {
        throw $error;
    }
    echo "Object profile already complete.\n";
}
