<?php

namespace spicyweb\neotests\fixtures;

use Craft;
use craft\test\fixtures\elements\EntryFixture;

/**
 * Class EntriesFixture
 *
 * @package spicyweb\neotests\fixtures
 * @author Spicy Web <plugins@spicyweb.com.au>
 * @since 3.6.0
 */
class EntriesFixture extends EntryFixture
{
    /**
     * @inheritdoc
     */
    public $dataFile = __DIR__ . '/data/entries.php';

    /**
     * @inheritdoc
     */
    public function beforeUnload(): void
    {
        parent::beforeUnload();

        // The test transaction has been rolled back by this point, so clear any field and entry type data cached
        // during the test (e.g. from a Neo-to-Matrix conversion) that no longer exists in the database
        Craft::$app->getFields()->reset();
        Craft::$app->getEntries()->reset();
    }
}
