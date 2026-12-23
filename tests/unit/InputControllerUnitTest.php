<?php

namespace spicyweb\neotests\unit;

use benf\neo\controllers\Input;
use benf\neo\Plugin as Neo;
use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\test\TestCase;
use UnitTester;

/**
 * Class InputControllerUnitTest
 *
 * @package spicyweb\neotests\unit
 * @author Spicy Web <plugins@spicyweb.com.au>
 * @since 5.5.17
 */
class InputControllerUnitTest extends TestCase
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    /**
     * Tests whether blocks can be rendered after a previous sibling that's missing from the block structure.
     */
    public function testRenderBlocksAfterSiblingMissingFromStructure(): void
    {
        $entry = $this->_entry();
        [, $block] = $entry->getFieldValue('neoField1')->status(null)->all();
        $this->_removeFromStructure($entry, $block);

        // The second block is a child of the first, so its parent won't be in the structure either
        $rendered = $this->_renderBlocks($entry, [
            ['level' => 1, 'prevSiblingId' => $block->id],
            ['level' => 2],
        ]);

        $this->assertSame([1, 2], array_column($rendered, 'level'));
    }

    /**
     * Tests whether blocks can be rendered under a parent block that's missing from the block structure.
     */
    public function testRenderBlocksUnderParentMissingFromStructure(): void
    {
        $entry = $this->_entry();
        [, $block] = $entry->getFieldValue('neoField1')->status(null)->all();
        $this->_removeFromStructure($entry, $block);

        $rendered = $this->_renderBlocks($entry, [
            ['level' => 2, 'parentId' => $block->id],
        ]);

        $this->assertSame([2], array_column($rendered, 'level'));
    }

    /**
     * Creates an entry with two top level blocks.
     *
     * @return Entry
     */
    private function _entry(): Entry
    {
        $block = [
            'level' => 1,
            'type' => 'plainText',
            'enabled' => true,
            'fields' => ['plainTextField' => 'Test'],
        ];
        $entry = new Entry();
        $entry->sectionId = 1;
        $entry->typeId = Craft::$app->getEntries()->getEntryTypeByUid('entrytype-00000000000000000000000001')->id;
        $entry->setAuthorId(1);
        $entry->title = 'Render blocks test';
        $entry->setFieldValue('neoField1', ['new1' => $block, 'new2' => $block]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry));

        return Entry::find()->id($entry->id)->status(null)->one();
    }

    private function _removeFromStructure(Entry $entry, $block): void
    {
        $fieldId = Craft::$app->getFields()->getFieldByHandle('neoField1')->id;
        $structureId = Neo::$plugin->blocks->getStructure($fieldId, $entry->id, $entry->siteId)->structureId;
        $this->assertTrue(Craft::$app->getStructures()->remove($structureId, $block));
    }

    /**
     * Calls the `neo/input/render-blocks` action for new plain text blocks on the given entry.
     */
    private function _renderBlocks(Entry $entry, array $blocks): array
    {
        $type = Neo::$plugin->blockTypes->getByHandle('plainText');
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setBodyParams([
            'fieldId' => Craft::$app->getFields()->getFieldByHandle('neoField1')->id,
            'blocks' => array_map(fn($block) => $block + [
                'type' => $type->id,
                'ownerId' => $entry->id,
                'enabled' => true,
            ], $blocks),
        ]);
        $controller = new Input('input', Neo::$plugin);

        return $controller->actionRenderBlocks()->data['blocks'];
    }
}
