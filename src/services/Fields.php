<?php

namespace benf\neo\services;

use benf\neo\elements\Block;
use benf\neo\elements\db\BlockQuery;
use benf\neo\Field;
use benf\neo\helpers\Memoize;
use benf\neo\jobs\ApplyNeoPropagationMethod;
use benf\neo\jobs\SaveBlockStructures;
use benf\neo\models\BlockStructure;
use benf\neo\models\BlockTypeGroup;
use benf\neo\Plugin as Neo;
use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\ElementCollection;
use craft\enums\PropagationMethod;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Html;
use craft\helpers\Queue;
use craft\services\Structures;
use Illuminate\Support\Collection;
use yii\base\Component;
use yii\base\InvalidArgumentException;

/**
 * Class Fields
 *
 * @package benf\neo\services
 * @author Spicy Web <plugins@spicyweb.com.au>
 * @author Benjamin Fleming
 * @since 2.0.0
 */
class Fields extends Component
{
    /**
     * @var bool
     * @since 2.7.1.1
     */
    private bool $_rebuildIfDeleted = false;

    /**
     * @var bool[]
     * @since 2.10.0
     */
    private array $_searchableBlockTypes = [];

    /**
     * Performs validation on a Neo field.
     *
     * @param Field $field The field to validate.
     * @return bool Whether validation was successful.
     */
    public function validate(Field $field): bool
    {
        $allBlockTypesValid = true;
        $anyBlockTypesAtTopLevel = false;
        $handles = [];

        foreach ($field->getBlockTypes() as $blockType) {
            $isBlockTypeValid = Neo::$plugin->blockTypes->validate($blockType, false);
            $allBlockTypesValid = $allBlockTypesValid && $isBlockTypeValid;
            $anyBlockTypesAtTopLevel = $anyBlockTypesAtTopLevel || $blockType->topLevel;

            if (isset($handles[$blockType->handle])) {
                $blockType->addError('handle', Craft::t('neo', "{label} \"{value}\" has already been taken.", [
                    'label' => $blockType->getAttributeLabel('handle'),
                    'value' => Html::encode($blockType->handle),
                ]));

                $allBlockTypesValid = false;
            } else {
                $handles[$blockType->handle] = true;
            }
        }

        if (!$anyBlockTypesAtTopLevel) {
            $field->addError('blockTypes', Craft::t('neo', 'Neo fields must have at least one block type allowed at the top level.'));
        }

        return $allBlockTypesValid && $anyBlockTypesAtTopLevel;
    }

    /**
     * Saves a Neo field's settings.
     *
     * @param Field $field The field to save.
     * @param bool $validate Whether to perform validation.
     * @return bool Whether saving was successful.
     * @throws \Throwable
     */
    public function save(Field $field, bool $validate = true): bool
    {
        $dbService = Craft::$app->getDb();
        $projectConfig = Craft::$app->getProjectConfig();
        $isValid = !$validate || $this->validate($field);

        if ($isValid && !$projectConfig->getIsApplyingExternalChanges()) {
            $transaction = $dbService->beginTransaction();
            try {
                // Delete the old block types first, in case there's a handle conflict with one of the new ones
                $oldBlockTypes = Neo::$plugin->blockTypes->getByFieldId($field->id);
                $oldBlockTypesById = [];

                foreach ($oldBlockTypes as $blockType) {
                    $oldBlockTypesById[$blockType->id] = $blockType;
                }

                foreach ($field->getBlockTypes() as $blockType) {
                    if (!$blockType->getIsNew()) {
                        unset($oldBlockTypesById[$blockType->id]);
                    }
                }

                foreach ($oldBlockTypesById as $blockType) {
                    Neo::$plugin->blockTypes->delete($blockType);
                }

                // Delete any old groups that were removed
                $oldGroups = Neo::$plugin->blockTypes->getGroupsByFieldId($field->id);
                $oldGroupsById = [];

                foreach ($oldGroups as $blockTypeGroup) {
                    $oldGroupsById[$blockTypeGroup->id] = $blockTypeGroup;
                }

                foreach ($field->getGroups() as $blockTypeGroup) {
                    if (!$blockTypeGroup->getIsNew()) {
                        unset($oldGroupsById[$blockTypeGroup->id]);
                    }
                }

                foreach ($oldGroupsById as $blockTypeGroup) {
                    Neo::$plugin->blockTypes->deleteGroup($blockTypeGroup);
                }

                // Save the new block types and groups, ensuring sort orders in the database are reset
                $currentGroup = null;
                $fieldItems = $field->getItems();

                foreach ($fieldItems as $sortOrder => $item) {
                    $item->fieldId = $field->id;
                    $item->sortOrder = $sortOrder + 1;

                    if ($item instanceof BlockTypeGroup) {
                        $table = '{{%neoblocktypegroups}}';
                        $currentGroup = $item;
                        Neo::$plugin->blockTypes->saveGroup($item);
                    } else {
                        $table = '{{%neoblocktypes}}';
                        $item->groupId = $currentGroup?->id;
                        Neo::$plugin->blockTypes->save($item, false);
                    }

                    Db::update($table, [
                        'sortOrder' => $item->sortOrder,
                    ], [
                        'id' => $item->id,
                    ], [], false);
                }

                // Ensure the item order in the project config has the correct number of items
                $oldItemOrder = $projectConfig->get('neo.orders.' . $field->uid);
                $newItemOrder = array_slice($oldItemOrder, 0, count($fieldItems));
                $projectConfig->set('neo.orders.' . $field->uid, $newItemOrder);

                $transaction->commit();

                Memoize::$blockTypesByFieldId[$field->id] = $field->getBlockTypes();
                Memoize::$blockTypeGroupsByFieldId[$field->id] = $field->getGroups();
            } catch (\Throwable $e) {
                $transaction->rollBack();

                throw $e;
            }
        }

        return $isValid;
    }

    /**
     * Deletes a Neo field.
     *
     * @param Field $field The field to delete.
     * @return bool Whether deletion was successful.
     * @throws \Throwable
     */
    public function delete(Field $field): bool
    {
        $dbService = Craft::$app->getDb();

        $transaction = $dbService->beginTransaction();
        try {
            $blockTypes = Neo::$plugin->blockTypes->getByFieldId($field->id);

            // sort block types so the sort order is descending
            // need to reverse to multi level blocks get deleted before the parent
            usort($blockTypes, fn($a, $b) => $b->sortOrder <=> $a->sortOrder);

            foreach ($blockTypes as $blockType) {
                Neo::$plugin->blockTypes->delete($blockType);
            }

            Neo::$plugin->blockTypes->deleteGroupsByFieldId($field->id);

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        return true;
    }

    /**
     * Saves a Neo field's value for a given element.
     *
     * @param Field $field The Neo field.
     * @param ElementInterface $owner The element that owns the Neo field.
     * @param bool $isNew
     * @throws \Throwable
     */
    public function saveValue(Field $field, ElementInterface $owner): void
    {
        $dbService = Craft::$app->getDb();
        $draftsService = Craft::$app->getDrafts();
        $elementsService = Craft::$app->getElements();
        $neoSettings = Neo::$plugin->getSettings();

        $this->_rebuildIfDeleted = false;
        $value = $owner->getFieldValue($field->handle);

        if ($value instanceof ElementCollection) {
            $blocks = $value->all();
            $saveAll = true;
        } else {
            $blocks = $value->getCachedResult();
            if ($blocks !== null) {
                $saveAll = false;
            } else {
                // Check for an existing block structure, in case $value has an outdated structureId
                $blockStructure = Neo::$plugin->blocks->getStructures([
                    'fieldId' => $field->id,
                    'ownerId' => $owner->id,
                    'siteId' => $owner->siteId,
                ])[0] ?? null;

                if ($blockStructure !== null) {
                    $value->structureId = $blockStructure->structureId;
                }

                $blocks = (clone $value)
                    ->drafts(null)
                    ->savedDraftsOnly()
                    ->status(null)
                    ->limit(null)
                    ->all();
                $saveAll = true;
            }
        }

        $blockIds = [];
        $sortOrder = 0;
        $structureModified = false;

        $transaction = $dbService->beginTransaction();

        try {
            foreach ($blocks as $block) {
                $sortOrder++;
                if ($saveAll || !$block->id || $block->forceSave) {
                    // Check if the sort order has changed and we need to resave the block structure
                    if ((int)$block->getSortOrder() !== $sortOrder) {
                        $structureModified = true;
                    }

                    $block->setOwner($owner);
                    // If the block already has an ID and primary owner ID, don't reassign it
                    if (!$block->id || !$block->primaryOwnerId) {
                        $block->primaryOwnerId = $owner->id;
                    }
                    $block->setSortOrder($sortOrder);
                    // $owner is already being saved, so it (and its own ancestors, if any) will get its
                    // `dateUpdated` timestamp updated on its own; no need for Craft 5.12+ to do that here as well.
                    // see https://github.com/craftcms/cms/issues/19594
                    $touchOwnersOnSave = property_exists($block, 'touchOwnersOnSave');
                    if ($touchOwnersOnSave) {
                        $block->touchOwnersOnSave = false;
                    }
                    try {
                        $elementsService->saveElement($block, false, true, $this->_hasSearchableBlockType($field, $block));
                    } finally {
                        if ($touchOwnersOnSave) {
                            $block->touchOwnersOnSave = true;
                        }
                    }

                    if (!$neoSettings->collapseAllBlocks) {
                        $block->cacheCollapsed();
                    }

                    // If this block's primary owner is $owner, and it’s a draft of another block whose owner is
                    // $owner's canonical (e.g. a draft block created by Field::_createBlocksFromSerializedData()),
                    // we can shed its draft data and relation with the canonical owner now
                    if (
                        $block->getPrimaryOwnerId() === $owner->id &&
                        $block->getIsDraft() &&
                        !$block->getIsUnpublishedDraft() &&
                        // $owner could be a draft or a non-canonical block, etc.
                        (!$owner->getIsCanonical()) &&
                        !$owner->getIsUnpublishedDraft()
                    ) {
                        $canonical = $block->getCanonical(true);
                        if ($canonical->getPrimaryOwnerId() === $owner->getCanonicalId()) {
                            $draftsService->removeDraftData($block);
                            Db::delete(Table::ELEMENTS_OWNERS, [
                                'elementId' => $canonical->id,
                                'ownerId' => $owner->id,
                            ]);
                        }
                    } elseif (
                        $block->getIsUnpublishedDraft() &&
                        $block->getPrimaryOwnerId() === $owner->id
                    ) {
                        $draftsService->removeDraftData($block);
                        $structureModified = true;
                    }
                } elseif ((int)$block->getSortOrder() !== $sortOrder) {
                    // Just update its sort order
                    $block->setSortOrder($sortOrder);
                    Db::update(Table::ELEMENTS_OWNERS, [
                        'sortOrder' => $sortOrder,
                    ], [
                        'elementId' => $block->id,
                        'ownerId' => $owner->id,
                    ], [], false);

                    $structureModified = true;
                }

                // Check if the block level has changed and we need to resave the block structure
                if ((!$structureModified && $block->level !== (int)$block->oldLevel) || !$block->structureId || !$block->id) {
                    $structureModified = true;
                }

                $blockIds[] = $block->id;
            }

            // Check if any different block IDs are in the structure compared with what we just saved, which could
            // happen e.g. when saving a provisional draft
            $structureId = (new Query())
                ->select(['structureId'])
                ->from(['{{%neoblockstructures}}'])
                ->where([
                    'fieldId' => $field->id,
                    'ownerId' => $owner->id,
                    'siteId' => $owner->siteId,
                ])
                ->scalar();

            if ($structureId) {
                $oldStructureBlocks = (new Query())
                    ->select(['elementId'])
                    ->from(Table::STRUCTUREELEMENTS)
                    ->where(['structureId' => $structureId])
                    ->andWhere('[[elementId]] IS NOT NULL')
                    ->column();
                $structureBlocksChanged = !empty(array_diff($oldStructureBlocks, $blockIds));
            } else {
                // Fall back to what `$this->_rebuildIfDeleted` ends up being
                $structureBlocksChanged = false;
            }

            $this->_deleteOtherBlocks($field, $owner, $blockIds);

            // We need to check if the blocks are different e.g any deletions so we can rebuild the structure
            if ($this->_rebuildIfDeleted || $structureBlocksChanged) {
                $structureModified = true;
            }

            if ($structureModified) {
                $newStructureId = $this->_saveNeoStructuresForSites($field, $owner, $blocks);

                // The old structure was deleted, so make sure the owner's block query doesn't still reference it,
                // otherwise it will return no blocks for the rest of the request (e.g. when the entry type is changed)
                if ($value instanceof BlockQuery) {
                    $value->structureId = $newStructureId;
                }
            }

            if (
                $field->propagationMethod !== PropagationMethod::All &&
                ($owner->propagateAll || !empty($owner->newSiteIds))
            ) {
                $ownerSiteIds = ArrayHelper::getColumn(ElementHelper::supportedSitesForElement($owner), 'siteId');
                $fieldSiteIds = $this->getSupportedSiteIds($field->propagationMethod, $owner, $field->propagationKeyFormat);
                $otherSiteIds = array_diff($ownerSiteIds, $fieldSiteIds);

                // If propagateAll isn't set, only deal with sites that the element was just propagated to for the first time
                if (!$owner->propagateAll) {
                    $preexistingOtherSiteIds = array_diff($otherSiteIds, $owner->newSiteIds);
                    $otherSiteIds = array_intersect($otherSiteIds, $owner->newSiteIds);
                } else {
                    $preexistingOtherSiteIds = [];
                }

                if (!empty($otherSiteIds)) {
                    // Get the owner element across each of those sites
                    $localizedOwners = $owner::find()
                        ->drafts($owner->getIsDraft())
                        ->provisionalDrafts($owner->isProvisionalDraft)
                        ->revisions($owner->getIsRevision())
                        ->id($owner->id)
                        ->siteId($otherSiteIds)
                        ->status(null)
                        ->all();

                    // Duplicate Neo blocks, ensuring we don't process the same blocks more than once
                    $handledSiteIds = [];

                    if ($value instanceof BlockQuery) {
                        $cachedQuery = (clone $value)->status(null);
                        $cachedQuery->setCachedResult($blocks);
                        $owner->setFieldValue($field->handle, $cachedQuery);
                    }

                    foreach ($localizedOwners as $localizedOwner) {
                        // Make sure we haven't already duplicated blocks for this site, via propagation from another site
                        if (isset($handledSiteIds[$localizedOwner->siteId])) {
                            continue;
                        }

                        // Find all of the field’s supported sites shared with this target
                        $sourceSupportedSiteIds = $this->getSupportedSiteIds($field->propagationMethod, $localizedOwner, $field->propagationKeyFormat);

                        // Do blocks in this target happen to share supported sites with a preexisting site?
                        if (
                            !empty($preexistingOtherSiteIds) &&
                            !empty($sharedPreexistingOtherSiteIds = array_intersect($preexistingOtherSiteIds, $sourceSupportedSiteIds)) &&
                            $preexistingLocalizedOwner = $owner::find()
                                ->drafts($owner->getIsDraft())
                                ->provisionalDrafts($owner->isProvisionalDraft)
                                ->revisions($owner->getIsRevision())
                                ->id($owner->id)
                                ->siteId($sharedPreexistingOtherSiteIds)
                                ->status(null)
                                ->one()
                        ) {
                            // Just resave Neo blocks for that one site, and let them propagate over to the new site(s) from there
                            $this->saveValue($field, $preexistingLocalizedOwner);
                        } else {
                            // Duplicate the blocks, but **don't track** the duplications, so the edit page doesn’t think
                            // its blocks have been replaced by the other sites’ blocks
                            $this->duplicateBlocks($field, $owner, $localizedOwner, force: true);
                        }

                        // Make sure we don't duplicate blocks for any of the sites that were just propagated to
                        $handledSiteIds = array_merge($handledSiteIds, array_flip($sourceSupportedSiteIds));
                    }

                    if ($value instanceof BlockQuery) {
                        $owner->setFieldValue($field->handle, $value);
                    }
                }
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Duplicates Neo blocks from one owner element to another.
     *
     * @param Field $field The Neo field to duplicate blocks for
     * @param ElementInterface $source The source element blocks should be duplicated from
     * @param ElementInterface $target The target element blocks should be duplicated to
     * @param bool $checkOtherSites Whether to duplicate blocks for the source element's other supported sites
     * @param bool $deleteOtherBlocks Whether to delete any blocks that belong to the element, which weren't included in the duplication
     * @param bool $force Whether to force duplication, even if it looks like only the block ownership was duplicated
     * @throws
     */
    public function duplicateBlocks(
        Field $field,
        ElementInterface $source,
        ElementInterface $target,
        bool $checkOtherSites = false,
        bool $deleteOtherBlocks = true,
        bool $force = false,
    ): void {
        $draftsService = Craft::$app->getDrafts();
        $elementsService = Craft::$app->getElements();
        $value = $source->getFieldValue($field->handle);

        if ($value instanceof Collection) {
            $blocks = $value->all();
        } else {
            $blocks = $value->getCachedResult() ?? (clone $value)->status(null)->all();
        }

        $newBlockIds = [];
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            $setCanonicalId = $target->getIsDerivative() && $target->getCanonical()->id !== $target->id;
            $newBlocks = [];
            $newBlocksTaskData = [];

            foreach ($blocks as $block) {
                // Temporarily remove the `structureId`, otherwise `updateCanonicalElement()` won't update the correct block
                $oldStructureId = $block->structureId;
                $block->structureId = null;
                $collapsed = $block->getCollapsed();
                $newBlock = null;
                $newAttributes = [
                    'canonicalId' => $setCanonicalId ? $block->getCanonicalId() : null,
                    'primaryOwner' => $target,
                    'owner' => $target,
                    'siteId' => $target->siteId,
                    'propagating' => false,
                    'sortOrder' => $block->getSortOrder(),
                ];

                if ($target->updatingFromDerivative && $block->getIsDerivative()) {
                    if (
                        ElementHelper::isRevision($source) ||
                        !empty($target->newSiteIds) ||
                        (!$source::trackChanges() || $source->isFieldModified($field->handle, true))
                    ) {
                        $newBlock = $elementsService->updateCanonicalElement($block, $newAttributes);
                        Db::upsert(Table::ELEMENTS_OWNERS, [
                            'elementId' => $newBlock->id,
                            'ownerId' => $target->id,
                            'sortOrder' => $block->getSortOrder(),
                        ], [
                            'sortOrder' => $block->getSortOrder(),
                        ], updateTimestamp: false);
                    } else {
                        $newBlock = $block->getCanonical();

                        if ($newBlock->trashed && !$block->trashed) {
                            $newBlock->trashed = false;
                        }
                    }
                } elseif ($block->primaryOwnerId === $target->id && $source->id !== $target->id) {
                    // Only the block ownership was duplicated, so just update its sort order for the target element
                    // (use upsert in case the row doesn’t exist though)
                    Db::upsert(Table::ELEMENTS_OWNERS, [
                        'elementId' => $block->id,
                        'ownerId' => $target->id,
                        'sortOrder' => $block->getSortOrder(),
                    ], [
                        'sortOrder' => $block->getSortOrder(),
                    ], updateTimestamp: false);

                    // Clean up after a bug that left cloned blocks in a draft state
                    if ($block->getIsUnpublishedDraft() && !$target->getIsDraft()) {
                        $draftsService->removeDraftData($block);
                        Db::delete(Table::ELEMENTS_OWNERS, [
                            'elementId' => $block->id,
                            'ownerId' => $source->id,
                        ]);
                    }

                    $newBlock = $block;
                } else {
                    $newBlock = $elementsService->duplicateElement($block, $newAttributes);
                }

                $newBlockIds[] = $newBlock->id;
                $block->structureId = $oldStructureId;

                // Levels not applying properly when saving drafts, so do it manually
                $newBlock->level = $block->level;

                $newBlock->setCollapsed($collapsed);
                $newBlock->cacheCollapsed();

                $newBlocksTaskData[] = [
                    'id' => $newBlock->id,
                    'sortOrder' => $newBlock->sortOrder,
                    'lft' => $newBlock->lft,
                    'rgt' => $newBlock->rgt,
                    'level' => $newBlock->level,
                ];
                $newBlocks[] = $newBlock;
            }

            // Delete any blocks that shouldn't be there anymore
            if ($deleteOtherBlocks) {
                $this->_deleteOtherBlocks($field, $target, $newBlockIds);
            }

            $this->_saveNeoStructuresForSites($field, $target, $newBlocks);

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        // Duplicate blocks for other sites as well?
        if ($checkOtherSites && $field->propagationMethod !== PropagationMethod::All) {
            // Find the target's site IDs that *aren't* supported by this site's Neo blocks
            $targetSiteIds = ArrayHelper::getColumn(ElementHelper::supportedSitesForElement($target), 'siteId');
            $fieldSiteIds = $this->getSupportedSiteIds($field->propagationMethod, $target, $field->propagationKeyFormat);
            $otherSiteIds = array_diff($targetSiteIds, $fieldSiteIds);

            if (!empty($otherSiteIds)) {
                // Get the original element and duplicated element for each of those sites
                /** @var Element[] $otherSources */
                $otherSources = $target::find()
                    ->drafts($source->getIsDraft())
                    ->provisionalDrafts($source->isProvisionalDraft)
                    ->revisions($source->getIsRevision())
                    ->id($source->id)
                    ->siteId($otherSiteIds)
                    ->status(null)
                    ->all();
                /** @var Element[] $otherTargets */
                $otherTargets = $target::find()
                    ->drafts($target->getIsDraft())
                    ->provisionalDrafts($target->isProvisionalDraft)
                    ->revisions($target->getIsRevision())
                    ->id($target->id)
                    ->siteId($otherSiteIds)
                    ->status(null)
                    ->indexBy('siteId')
                    ->all();

                // Duplicate Neo blocks, ensuring we don't process the same blocks more than once
                $handledSiteIds = [];

                foreach ($otherSources as $otherSource) {
                    // Make sure the target actually exists for this site
                    if (!isset($otherTargets[$otherSource->siteId])) {
                        continue;
                    }

                    // Make sure we haven't already duplicated blocks for this site, via propagation from another site
                    if (in_array($otherSource->siteId, $handledSiteIds, false)) {
                        continue;
                    }

                    $otherTargets[$otherSource->siteId]->updatingFromDerivative = $target->updatingFromDerivative;
                    $this->duplicateBlocks($field, $otherSource, $otherTargets[$otherSource->siteId]);

                    // Make sure we don't duplicate blocks for any of the sites that were just propagated to
                    $sourceSupportedSiteIds = $this->getSupportedSiteIds($field->propagationMethod, $otherSource, $field->propagationKeyFormat);
                    $handledSiteIds = array_merge($handledSiteIds, $sourceSupportedSiteIds);
                }
            }
        }
    }

    /**
     * Duplicates block ownership relations for a new draft element.
     *
     * @param Field $field The Neo field
     * @param ElementInterface $canonical The canonical element
     * @param ElementInterface $draft The draft element
     * @since 3.0.0
     * @see \craft\services\Matrix::duplicateOwnership()
     */
    public function duplicateOwnership(Field $field, ElementInterface $canonical, ElementInterface $draft): void
    {
        if (!$canonical->getIsCanonical()) {
            throw new InvalidArgumentException('The source element must be canonical.');
        }

        if (!$draft->getIsDraft()) {
            throw new InvalidArgumentException('The target element must be a draft.');
        }

        // Save the block structures for the draft
        // Its nested element ownership will be duplicated by Drafts::createDraft()
        foreach (ArrayHelper::getColumn(ElementHelper::supportedSitesForElement($draft), 'siteId') as $siteId) {
            $blocks = Block::find()
                ->ownerId($canonical->id)
                ->fieldId($field->id)
                ->siteId($siteId)
                ->structureId(
                    (new Query())
                        ->select(['structureId'])
                        ->from(['{{%neoblockstructures}}'])
                        ->where([
                            'fieldId' => $field->id,
                            'ownerId' => $canonical->id,
                            'siteId' => $siteId,
                        ])
                        ->scalar()
                )
                ->unique()
                ->status(null)
                // Account for a bug that left cloned blocks in a draft state
                ->drafts(null)
                ->all();

            // Opt out of creating structures for other supported sites - we'll be doing that from here if necessary
            $this->_saveNeoStructuresForSites($field, $draft, $blocks, $siteId, false);
        }
    }

    /**
     * Creates revisions for all the blocks that belong to the given canonical element, and assigns those
     * revisions to the given owner revision.
     *
     * @param Field $field The Neo field
     * @param ElementInterface $canonical The canonical element
     * @param ElementInterface $revision The revision element
     * @since 3.0.0
     * @see \craft\services\Matrix::createRevisionBlocks()
     */
    public function createRevisionBlocks(Field $field, ElementInterface $canonical, ElementInterface $revision): void
    {
        $supportedSiteIds = fn($element) => ArrayHelper::getColumn(ElementHelper::supportedSitesForElement($element), 'siteId');
        $blocks = [];

        foreach ($supportedSiteIds($canonical) as $siteId) {
            $blocks[$siteId] = Block::find()
                ->ownerId($canonical->id)
                ->fieldId($field->id)
                ->siteId($siteId)
                ->structureId($this->_getStructureId($field, $canonical, $siteId))
                ->unique()
                ->status(null)
                ->all();
        }

        $revisionsService = Craft::$app->getRevisions();
        $queue = Craft::$app->getConfig()->getGeneral()->runQueueAutomatically
            ? Craft::$app->getQueue()
            : null;
        $ownershipData = [];
        $jobData = [];
        $nonJobData = [];
        $processedSites = [];
        $otherSites = [];

        foreach ($blocks as $siteId => $siteBlocks) {
            // Don't bother if we've already processed the blocks for this site
            if (isset($processedSites[$siteId])) {
                continue;
            }

            $supportedSites = null;

            foreach ($siteBlocks as $block) {
                if ($supportedSites === null) {
                    $supportedSites = $supportedSiteIds($block);
                }

                // Don't bother if the block doesn't have a supported site, likely the owner is disabled for the site now
                if (!in_array($block->siteId, $supportedSites)) {
                    continue;
                }

                $blockRevisionId = $revisionsService->createRevision($block, null, null, [
                    'primaryOwnerId' => $revision->id,
                    'saveOwnership' => false,
                ]);
                $ownershipData[] = [$blockRevisionId, $revision->id, $block->sortOrder];

                if ($queue !== null) {
                    // Store the job data for block structure creation
                    $jobData[$siteId][] = [
                        'id' => $blockRevisionId,
                        'level' => $block->level,
                        'lft' => $block->lft,
                        'rgt' => $block->rgt,
                    ];
                } else {
                    // Because querying for blocks with the revision IDs doesn't work yet...
                    // I wish `$revisionsService->createRevision()` returned the revision element and not just the ID
                    $cloneBlock = clone $block;
                    $cloneBlock->id = $blockRevisionId;
                    $cloneBlock->ownerId = $revision->id;
                    $cloneBlock->structureId = null;
                    $nonJobData[$siteId][] = $cloneBlock;
                }
            }

            foreach ($supportedSites ?? [] as $supportedSite) {
                $processedSites[$supportedSite] = true;
            }

            $otherSites[$siteId] = $supportedSites;
        }

        Db::batchInsert(
            Table::ELEMENTS_OWNERS,
            ['elementId', 'ownerId', 'sortOrder'],
            array_unique($ownershipData, SORT_REGULAR),
        );

        // Ensure unedited revision blocks have their primaryOwnerId updated,
        // so they don't get deleted for newer owners when an older owner gets pruned
        foreach ($ownershipData as $ownershipRow) {
            Db::update('{{%neoblocks}}', [
                'primaryOwnerId' => $ownershipRow[1],
            ], [
                'id' => $ownershipRow[0],
            ], [], false);
        }

        foreach ($jobData as $siteId => $data) {
            $queue->push(new SaveBlockStructures([
                'fieldId' => $field->id,
                'ownerId' => $revision->id,
                'siteId' => $siteId,
                'otherSupportedSiteIds' => $otherSites[$siteId],
                'blocks' => $data,
            ]));
        }

        foreach ($nonJobData as $siteId => $siteBlocks) {
            $this->_saveNeoStructuresForSites($field, $revision, $nonJobData[$siteId], $siteId);
        }
    }

    /**
     * Merges recent canonical Neo block changes into the given Neo field’s blocks.
     *
     * @param Field $field The Neo field
     * @param ElementInterface $owner The element the field is associated with
     * @return void
     * @since 2.11.0
     * @see \craft\services\Matrix::mergeCanonicalChanges()
     */
    public function mergeCanonicalChanges(Field $field, ElementInterface $owner): void
    {
        $localizedOwners = $owner::find()
            ->id($owner->id ?: false)
            ->siteId(['not', $owner->siteId])
            ->drafts($owner->getIsDraft())
            ->provisionalDrafts($owner->isProvisionalDraft)
            ->revisions($owner->getIsRevision())
            ->status(null)
            ->ignorePlaceholders()
            ->indexBy('siteId')
            ->all();
        $localizedOwners[$owner->siteId] = $owner;

        $canonicalOwners = $owner::find()
            ->id($owner->getCanonicalId())
            ->siteId(array_keys($localizedOwners))
            ->status(null)
            ->ignorePlaceholders()
            ->all();

        $elementsService = Craft::$app->getElements();
        $structuresService = Craft::$app->getStructures();
        $handledSiteIds = [];

        foreach ($canonicalOwners as $canonicalOwner) {
            if (isset($handledSiteIds[$canonicalOwner->siteId])) {
                continue;
            }

            $allBlocks = [];
            $newBlocks = [];
            $nextBlockSortOrder = 1;

            $canonicalBlocks = Block::find()
                ->fieldId($field->id)
                ->primaryOwnerId($canonicalOwner->id)
                ->siteId($canonicalOwner->siteId)
                ->status(null)
                ->trashed(null)
                ->ignorePlaceholders()
                ->indexBy('id')
                ->orderBy(['lft' => SORT_ASC])
                ->all();

            $derivativeBlocks = Block::find()
                ->fieldId($field->id)
                ->ownerId($owner->id)
                ->siteId($canonicalOwner->siteId)
                ->status(null)
                ->trashed(null)
                ->andWhere(['not', ['structureelements.structureId' => null]])
                ->ignorePlaceholders()
                ->indexBy('canonicalId')
                ->all();

            $derivativeStructureId = (new Query())
                ->select(['structureId'])
                ->from(['{{%neoblockstructures}}'])
                ->where([
                    'fieldId' => $field->id,
                    'ownerId' => $owner->id,
                    'siteId' => $canonicalOwner->siteId,
                ])
                ->scalar();

            foreach ($canonicalBlocks as $canonicalBlock) {
                $newBlock = null;
                $structureMode = null;

                if (isset($derivativeBlocks[$canonicalBlock->id])) {
                    $derivativeBlock = $derivativeBlocks[$canonicalBlock->id];

                    if ($canonicalBlock->trashed) {
                        if ($derivativeBlock->dateUpdated == $derivativeBlock->dateCreated) {
                            $elementsService->deleteElement($derivativeBlock);
                        }
                    } elseif (!$derivativeBlock->trashed) {
                        if (ElementHelper::isOutdated($derivativeBlock)) {
                            if (!$owner->isProvisionalDraft && $derivativeBlock->sortOrder != $nextBlockSortOrder) {
                                $derivativeBlock->sortOrder = $nextBlockSortOrder;
                                $structureMode = Structures::MODE_AUTO;
                            }

                            $elementsService->mergeCanonicalChanges($derivativeBlock);
                            $allBlocks[] = $newBlock = $derivativeBlock;
                        } else {
                            $allBlocks[] = $derivativeBlock;
                        }
                    }
                } elseif (!$canonicalBlock->trashed && $canonicalBlock->dateUpdated > $owner->dateCreated) {
                    $allBlocks[] = $newBlock = $elementsService->duplicateElement($canonicalBlock, [
                        'canonicalId' => $canonicalBlock->id,
                        'level' => $canonicalBlock->level,
                        'primaryOwnerId' => $owner->id,
                        'owner' => $localizedOwners[$canonicalBlock->siteId],
                        'propagating' => false,
                        'siteId' => $canonicalBlock->siteId,
                        'structureId' => null,
                    ]);
                    $structureMode = Structures::MODE_INSERT;
                }

                if ($derivativeStructureId && $structureMode !== null) {
                    if (count($allBlocks) > 1) {
                        $prevBlock = $allBlocks[count($allBlocks) - 2];

                        if ($prevBlock->level < $newBlock->level) {
                            // $newBlock is the first child block and we need to prepend
                            $method = 'prepend';
                        } elseif ($prevBlock->level === $newBlock->level && $prevBlock->sortOrder === $newBlock->sortOrder) {
                            // $prevBlock was duplicated from the canonical owner, created above $newBlock
                            $method = 'moveBefore';
                        } else {
                            $method = 'moveAfter';
                        }

                        // If $prevBlock->level is higher, then $newBlock is a sibling of one of $prevBlock's ancestors,
                        // so we'll need to move $newBlock after that ancestor
                        if ($prevBlock->level > $newBlock->level) {
                            for ($i = count($allBlocks) - 3; $i >= 0; $i--) {
                                if ($allBlocks[$i]->level == $newBlock->level) {
                                    $prevBlock = $allBlocks[$i];
                                    break;
                                }
                            }
                        }

                        $structuresService->$method($derivativeStructureId, $newBlock, $prevBlock, $structureMode);
                    } else {
                        // Put it at the top
                        $structuresService->prependToRoot($derivativeStructureId, $newBlock, $structureMode);
                    }
                }

                if ($newBlock !== null) {
                    $newBlocks[] = $newBlock;
                    $nextBlockSortOrder++;
                }
            }

            if (!$derivativeStructureId && !empty($newBlocks)) {
                // No derivative structure exists, and these blocks have to go somewhere, so create one
                $this->_saveNeoStructuresForSites($field, $owner, $newBlocks, $canonicalOwner->siteId);
            }

            $siteIds = $this->getSupportedSiteIds($field->propagationMethod, $canonicalOwner, $field->propagationKeyFormat);

            foreach ($siteIds as $siteId) {
                $handledSiteIds[$siteId] = true;
            }
        }
    }

    /**
     * Returns the site IDs that are supported by Neo blocks for the given propagation method and owner element.
     *
     * @param PropagationMethod $propagationMethod
     * @param ElementInterface $owner
     * @param string|null $propagationKeyFormat
     * @return int[]
     * @throws
     * @since 2.5.10
     */
    public function getSupportedSiteIds(PropagationMethod $propagationMethod, ElementInterface $owner, ?string $propagationKeyFormat = null): array
    {
        /** @var Element $owner */
        /** @var Site[] $allSites */
        $allSites = ArrayHelper::index(Craft::$app->getSites()->getAllSites(), 'id');
        $ownerSiteIds = ArrayHelper::getColumn(ElementHelper::supportedSitesForElement($owner), 'siteId');
        $siteIds = [];

        if ($propagationMethod === PropagationMethod::Custom && $propagationKeyFormat !== null) {
            $view = Craft::$app->getView();
            $elementsService = Craft::$app->getElements();
            $propagationKey = $view->renderObjectTemplate($propagationKeyFormat, $owner);
        }

        foreach ($ownerSiteIds as $siteId) {
            switch ($propagationMethod) {
                case PropagationMethod::None:
                    $include = $siteId == $owner->siteId;
                    break;
                case PropagationMethod::SiteGroup:
                    $include = $allSites[$siteId]->groupId == $allSites[$owner->siteId]->groupId;
                    break;
                case PropagationMethod::Language:
                    $include = $allSites[$siteId]->language == $allSites[$owner->siteId]->language;
                    break;
                case PropagationMethod::Custom:
                    if (!isset($propagationKey)) {
                        $include = true;
                    } else {
                        $siteOwner = $elementsService->getElementById($owner->id, get_class($owner), $siteId);
                        $include = $siteOwner && $propagationKey === $view->renderObjectTemplate($propagationKeyFormat, $siteOwner);
                    }
                    break;
                default:
                    $include = true;
                    break;
            }

            if ($include) {
                $siteIds[] = $siteId;
            }
        }

        return $siteIds;
    }

    /**
     * Returns the site IDs that are supported by Neo blocks for the given propagation method and owner element.
     *
     * @param Field $field
     * @param ElementInterface $owner
     * @return int[]
     * @throws
     * @since 2.5.10
     */
    public function getSupportedSiteIdsExCurrent(Field $field, ElementInterface $owner): array
    {
        // we need to setup the structure for the other supported sites too.
        // must be immediate to show changes on the front end.
        $supported = $this->getSupportedSiteIds($field->propagationMethod, $owner, $field->propagationKeyFormat);

        // remove the current
        if (($key = array_search($owner->siteId, $supported)) !== false) {
            array_splice($supported, $key, 1);
        }

        return $supported;
    }

    public function getNeoFields(): array
    {
        return array_filter(
            Craft::$app->getFields()->getAllFields(),
            fn($field) => $field instanceof Field
        );
    }

    /**
     * Applies a Neo field's propagation method to its blocks.
     *
     * @param Field $field
     * @since 4.0.0
     */
    public function applyPropagationMethod(Field $field): void
    {
        Queue::push(new ApplyNeoPropagationMethod([
            'criteria' => [
                'fieldId' => $field->id,
            ],
        ]));
    }

    // Private Methods
    // =========================================================================

    /**
     * Deletes blocks from an owner element
     *
     * @param Field $field The Neo field
     * @param ElementInterface The owner element
     * @param int[] $except Block IDs that should be left alone
     * @throws \Throwable if reasons
     */
    private function _deleteOtherBlocks(Field $field, ElementInterface $owner, array $except): void
    {
        $supportedSites = $this->getSupportedSiteIds($field->propagationMethod, $owner, $field->propagationKeyFormat);
        $supportedSitesCount = count($supportedSites);

        if ($supportedSitesCount > 1 && $field->propagationMethod !== PropagationMethod::None) {
            foreach ($supportedSites as $site) {
                $this->_deleteNeoBlocksAndStructures($field, $owner, $except, $site);
            }
        } else {
            $this->_deleteNeoBlocksAndStructures($field, $owner, $except);
        }
    }

    /**
     * Deletes Neo blocks and block structures for a given field, owner and site.
     *
     * @param Field $field
     * @param ElementInterface $owner
     * @param int[] $except Block IDs that should be left alone
     * @param int|null $sId the site ID; if this is null, the owner's site ID will be used
     * @since 2.4.3
     */
    private function _deleteNeoBlocksAndStructures(Field $field, ElementInterface $owner, array $except, ?int $sId = null): void
    {
        $siteId = $sId ?? $owner->siteId;

        /** @var Element $owner */
        $blocks = Block::find()
            ->status(null)
            ->ownerId($owner->id)
            ->fieldId($field->id)
            ->siteId($siteId)
            ->inReverse()
            ->andWhere(['not', ['elements.id' => $except]])
            ->all();

        $elementsService = Craft::$app->getElements();
        $deleteOwnership = [];

        foreach ($blocks as $block) {
            $block->forgetCollapsed();

            if ($block->primaryOwnerId === $owner->id) {
                $elementsService->deleteElement($block);
            } else {
                // Just delete the ownership relation
                $deleteOwnership[] = $block->id;
            }
        }

        if ($deleteOwnership) {
            Db::delete(Table::ELEMENTS_OWNERS, [
                'elementId' => $deleteOwnership,
                'ownerId' => $owner->id,
            ]);
        }

        // If there are blocks to delete, then we need to rebuild the block structure
        if (!empty($blocks)) {
            $this->_rebuildIfDeleted = true;
        }

        // Restore any 'except' blocks that were previously deleted
        $keepBlocks = Block::find()
            ->status(null)
            ->trashed()
            ->ownerId($owner->id)
            ->fieldId($field->id)
            ->siteId($siteId)
            ->andWhere(['elements.id' => $except])
            ->all();

        foreach ($keepBlocks as $block) {
            $elementsService->restoreElement($block);
        }
    }

    /**
     * Saves Neo block structures for a given field, owner and site.
     *
     * @param Field $field
     * @param ElementInterface $owner
     * @param Block[] $blocks Block IDs that should be left alone
     * @param int|null $sId the site ID; if this is null, the owner's site ID will be used
     * @param bool $saveForOtherSupportedSites
     * @return int The ID of the new structure
     */
    private function _saveNeoStructuresForSites(
        Field $field,
        ElementInterface $owner,
        $blocks,
        ?int $sId = null,
        $saveForOtherSupportedSites = true,
    ): int {
        $siteId = $sId ?? $owner->siteId;

        // Delete any existing block structures associated with this field/owner/site combination
        $blockStructures = Neo::$plugin->blocks->getStructures([
            'fieldId' => $field->id,
            'ownerId' => $owner->id,
            'siteId' => $siteId,
        ]);
        foreach ($blockStructures as $blockStructure) {
            Neo::$plugin->blocks->deleteStructure($blockStructure, true);
        }

        $blockStructure = new BlockStructure();
        $blockStructure->fieldId = (int)$field->id;
        $blockStructure->ownerId = (int)$owner->id;
        $blockStructure->siteId = (int)$siteId;

        Neo::$plugin->blocks->saveStructure($blockStructure);
        Neo::$plugin->blocks->buildStructure($blocks, $blockStructure);
        $structureId = (int)$blockStructure->structureId;

        // If this is a multi-site Craft project, these blocks have other supported sites and we haven't explicitly
        // disabled saving of structures for those other sites, then save them for those other sites here, since we've
        // already built the block structure
        if (!$saveForOtherSupportedSites) {
            return $structureId;
        }

        $supported = $this->getSupportedSiteIdsExCurrent($field, $owner, $field->propagationKeyFormat);

        foreach ($supported as $s) {
            $otherBlockStructures = Neo::$plugin->blocks->getStructures([
                'fieldId' => $field->id,
                'ownerId' => $owner->id,
                'siteId' => $s,
            ]);
            foreach ($otherBlockStructures as $otherBlockStructure) {
                Neo::$plugin->blocks->deleteStructure($otherBlockStructure);
            }

            $multiBlockStructure = $blockStructure;
            $multiBlockStructure->id = null;
            $multiBlockStructure->siteId = $s;

            Neo::$plugin->blocks->saveStructure($multiBlockStructure);
        }

        return $structureId;
    }

    /**
     * Checks whether a block should be considered searchable.
     *
     * @param Field $field
     * @param Block $block
     * @return bool
     * @throws InvalidArgumentException if $block doesn't belong to $field
     * @since 2.10.0
     */
    private function _hasSearchableBlockType(Field $field, Block $block): bool
    {
        if ($block->fieldId != $field->id) {
            throw new InvalidArgumentException('Incompatible Neo field and block');
        }

        // Just say yes if the setting is disabled
        if (!Neo::$plugin->getSettings()->optimiseSearchIndexing) {
            return true;
        }

        $typeId = $block->typeId;

        if (!isset($this->_searchableBlockTypes[$typeId])) {
            // A Neo block type should only be searchable if all of the following apply:
            // 1. the Neo field it belongs to is searchable
            // 2. it has a field layout
            // 3. the field layout has any searchable sub-fields
            $this->_searchableBlockTypes[$typeId] = $field->searchable && !empty(array_filter(
                $block->getType()->getFieldLayout()->getCustomFields(),
                fn($subField) => $subField->searchable
            ));
        }

        return $this->_searchableBlockTypes[$typeId];
    }

    /**
     * Gets a block structure ID.
     *
     * @param Field $field
     * @param ElementInterface $owner
     * @param int|null $siteId The site ID of the structure to get. If null, then $owner->siteId will be used.
     * @return int|null
     */
    private function _getStructureId(Field $field, ElementInterface $owner, ?int $siteId = null): ?int
    {
        return (new Query())
            ->select(['nbs.structureId'])
            ->from(['nbs' => '{{%neoblockstructures}}'])
            ->where([
                'ownerId' => $owner->id,
                'siteId' => $siteId ?? $owner->siteId,
                'fieldId' => $field->id,
            ])
            ->scalar();
    }
}
