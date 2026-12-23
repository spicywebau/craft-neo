<?php

/*
The `Input::actionUpdateVisibleElements()` method is based on a large section of the
`\craft\controllers\ElementsController::actionSaveDraft()` method, from Craft CMS 4.3.6.1,
by Pixel & Tonic, Inc.
https://github.com/craftcms/cms/blob/4.3.6.1/src/controllers/ElementsController.php#L1113
Craft CMS is released under the terms of the Craft License, a copy of which is included below.
https://github.com/craftcms/cms/blob/4.3.6.1/LICENSE.md

Copyright © Pixel & Tonic

Permission is hereby granted to any person obtaining a copy of this software
(the “Software”) to use, copy, modify, merge, publish and/or distribute copies
of the Software, and to permit persons to whom the Software is furnished to do
so, subject to the following conditions:

1. **Don’t plagiarize.** The above copyright notice and this license shall be
   included in all copies or substantial portions of the Software.

2. **Don’t use the same license on more than one project.** Each licensed copy
   of the Software shall be actively installed in no more than one production
   environment at a time.

3. **Don’t mess with the licensing features.** Software features related to
   licensing shall not be altered or circumvented in any way, including (but
   not limited to) license validation, payment prompts, feature restrictions,
   and update eligibility.

4. **Pay up.** Payment shall be made immediately upon receipt of any notice,
   prompt, reminder, or other message indicating that a payment is owed.

5. **Follow the law.** All use of the Software shall not violate any applicable
   law or regulation, nor infringe the rights of any other person or entity.

Failure to comply with the foregoing conditions will automatically and
immediately result in termination of the permission granted hereby. This
license does not include any right to receive updates to the Software or
technical support. Licensees bear all risk related to the quality and
performance of the Software and any modifications made or obtained to it,
including liability for actual and consequential harm, such as loss or
corruption of data, and any necessary service, repair, or correction.

THE SOFTWARE IS PROVIDED “AS IS”, WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES, OR OTHER
LIABILITY, INCLUDING SPECIAL, INCIDENTAL AND CONSEQUENTIAL DAMAGES, WHETHER IN
AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION
WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
*/

namespace benf\neo\controllers;

use benf\neo\elements\Block;
use benf\neo\fieldlayoutelements\ChildBlocksUiElement;
use benf\neo\Plugin as Neo;
use Craft;
use craft\base\Element;
use craft\helpers\ArrayHelper;
use craft\helpers\StringHelper;
use craft\records\StructureElement;
use craft\web\Controller;
use craft\web\View;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Class Input
 *
 * @package benf\neo\controllers
 * @author Spicy Web <plugins@spicyweb.com.au>
 * @author Benjamin Fleming
 * @since 2.0.0
 */
class Input extends Controller
{
    /**
     * Renders pasted or cloned input blocks.
     * @throws
     * @return Response
     */
    public function actionRenderBlocks(): Response
    {
        $this->requireAcceptsJson();
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $view = $this->getView();
        $draftsService = Craft::$app->getDrafts();
        $elementsService = Craft::$app->getElements();
        $structuresService = Craft::$app->getStructures();

        $blocks = $request->getRequiredBodyParam('blocks');
        $fieldId = $request->getRequiredBodyParam('fieldId');
        $siteId = $request->getParam('siteId', Craft::$app->getSites()->getPrimarySite()->id);
        $namespace = $request->getParam('namespace');

        // Remove the ending section from the namespace, since we're adding it back in later
        if (($whereToStop = strrpos($namespace, '[')) !== false) {
            $namespace = substr($namespace, 0, $whereToStop);
        }

        $field = Craft::$app->getFields()->getFieldById($fieldId);
        $renderedBlocks = [];
        $user = static::currentUser();
        $prevBlockAtLevel = [];
        $prevBlockLevel = null;

        foreach ($blocks as $rawBlock) {
            $type = Neo::$plugin->blockTypes->getById((int)$rawBlock['type']);
            $ownerId = $rawBlock['ownerId'] ?? null;
            $block = new Block();
            if ($ownerId) {
                $block->ownerId = $ownerId;
            }
            $block->fieldId = $fieldId;
            $block->typeId = $rawBlock['type'];
            $block->level = $rawBlock['level'];
            $block->enabled = isset($rawBlock['enabled']) && (bool)$rawBlock['enabled'];
            $block->setCollapsed(isset($rawBlock['collapsed']) && (bool)$rawBlock['collapsed']);
            $block->siteId = $siteId;
            $block->uid = StringHelper::UUID();

            // Try to set parentId/prevSiblingId on block if not specified and this isn't the first block
            for ($i = $prevBlockLevel ?? 0; $i > $block->level; $i--) {
                $prevBlockAtLevel[$i] = null;
            }

            $prevBlock = $prevBlockLevel
                ? ($prevBlockAtLevel[$prevBlockLevel] ?? null)
                : null;

            if (empty($rawBlock['parentId']) && isset($prevBlockAtLevel[$block->level - 1])) {
                $rawBlock['parentId'] = $prevBlockAtLevel[$block->level - 1]->id;
            }

            if (empty($rawBlock['prevSiblingId']) && $prevBlock?->level === $block->level) {
                $rawBlock['prevSiblingId'] = $prevBlock->id;
            }

            if (
                !empty($rawBlock['parentId']) &&
                (
                    !is_string($rawBlock['parentId']) ||
                    !str_starts_with($rawBlock['parentId'], 'new')
                )
            ) {
                $block->setParentId($rawBlock['parentId']);
            }

            if (!empty($rawBlock['content'])) {
                $block->setFieldValues($rawBlock['content']);
            }

            if ($ownerId && !$elementsService->canSave($block, $user)) {
                throw new ForbiddenHttpException('User not authorized to create this element.');
            }

            $block->setScenario(Element::SCENARIO_ESSENTIALS);

            if ($ownerId) {
                $draftsService->saveElementAsDraft($block, $user->id, markAsSaved: false);
               
                // If the owner supports drafts, temporarily save the block's position in the block structure before
                // rendering the block template, so the block template shows the correct visible field layout elements
                $structure = $elementsService->canCreateDrafts($block->getOwner())
                    ? Neo::$plugin->blocks->getStructure($fieldId, $ownerId, $siteId)?->getStructure()
                    : null;

                // The stored structure may not contain every block the owner has, in which case the new block can't be
                // positioned relative to the missing one, so render it without a structure position instead
                $referenceId = $rawBlock['prevSiblingId'] ?? $rawBlock['parentId'] ?? null;

                if ($structure !== null && (
                    $referenceId === null ||
                    StructureElement::find()
                        ->where(['structureId' => $structure->id, 'elementId' => (int)$referenceId])
                        ->exists()
                )) {
                    if (isset($rawBlock['prevSiblingId'])) {
                        $structuresService->moveAfter($structure->id, $block, (int)$rawBlock['prevSiblingId']);
                    } elseif (isset($rawBlock['parentId'])) {
                        $structuresService->prepend($structure->id, $block, (int)$rawBlock['parentId']);
                    } else {
                        // First block in the field
                        $structuresService->prependToRoot($structure->id, $block);
                    }
                }
            }

            $view->startScriptBuffer();
            $view->startHtmlBuffer();

            $html = $view->renderTemplate('neo/block.twig', [
                'handle' => $namespace ?? $field->handle,
                'block' => $block,
                'static' => false,
                'isFresh' => true,
                'collapsed' => false,
            ]);

            $bodyHtml = $view->getBodyHtml();
            $headHtml = $view->getHeadHtml();
            $view->clearScriptBuffer();
            $view->clearHtmlBuffer();

            $renderedBlocks[] = [
                'blockHtml' => $html,
                'bodyHtml' => $bodyHtml,
                'headHtml' => $headHtml,
                'collapsed' => $block->getCollapsed(),
                'type' => (int)$type->id,
                'level' => $block->level,
                'enabled' => $block->enabled,
                'id' => $block->id ?? "new{$block->unsavedId}",
                'uuid' => $block->uid,
            ];

            $prevBlockAtLevel[$block->level] = $block;
            $prevBlockLevel = $block->level;
        }

        return $this->asSuccess(data: [
            'blocks' => $renderedBlocks,
        ]);
    }

    /**
     * Saves the expanded/collapsed state of a block.
     *
     * @return Response
     */
    public function actionSaveExpansion(): Response
    {
        $this->requireAcceptsJson();
        $this->requirePostRequest();

        $requestService = Craft::$app->getRequest();
        $sitesService = Craft::$app->getSites();

        $expanded = $requestService->getRequiredParam('expanded');
        $blockId = $requestService->getRequiredParam('blockId');

        // If the `siteId` parameter wasn't passed, then this Craft installation has only one site, thus we can just
        // grab the primary site ID.
        $siteId = $requestService->getParam('siteId', $sitesService->getPrimarySite()->id);

        $return = $this->asJson([
            'success' => false,
            'blockId' => $blockId,
            'siteId' => $siteId,
        ]);

        $block = $blockId ? Neo::$plugin->blocks->getBlockById($blockId, $siteId) : null;

        // Only set the collapsed state if `collapseAllBlocks` is disabled; if `collapseAllBlocks` is enabled, a block's
        // original collapsed state will be preserved in case the setting is disabled in the future
        if ($block && !Neo::$plugin->getSettings()->collapseAllBlocks) {
            $block->setCollapsed(!$expanded);
            $block->cacheCollapsed();

            // Also set the canonical block to the new state if this is a derivative block owned by a provisional draft
            if ($block->getOwner()->isProvisionalDraft && !$block->getIsCanonical()) {
                $canonicalBlock = $block->getCanonical();
                $canonicalBlock->setCollapsed(!$expanded);
                $canonicalBlock->cacheCollapsed();
            }

            $return = $this->asJson([
                'success' => true,
                'blockId' => $blockId,
                'siteId' => $siteId,
                'expanded' => !$block->getCollapsed(),
            ]);
        }

        return $return;
    }

    /**
     * Gets data for which fields on a block should be visible.
     *
     * @return Response
     * @since 3.7.0
     */
    public function actionUpdateVisibleElements(): Response
    {
        $this->requireAcceptsJson();
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $elementsService = Craft::$app->getElements();
        $fieldsService = Craft::$app->getFields();
        $blocksData = $request->getRequiredBodyParam('blocks');
        $fieldId = $request->getRequiredBodyParam('fieldId');
        $ownerCanonicalId = $request->getRequiredBodyParam('ownerCanonicalId');
        $ownerDraftId = $request->getBodyParam('ownerDraftId');
        $isProvisionalDraft = $request->getRequiredBodyParam('isProvisionalDraft');
        $siteId = $request->getRequiredBodyParam('siteId');
        $sortOrder = $request->getRequiredBodyParam('sortOrder');
        $blockUuids = $request->getRequiredBodyParam('blockUuids');

        $canonicalOwner = $elementsService->getElementById($ownerCanonicalId, null, $siteId);
        $draftsQueryMethod = $isProvisionalDraft ? 'provisionalDrafts' : 'drafts';

        // Get the current draft, or just use the canonical owner if no draft ID provided
        $draft = $ownerDraftId === null ? $canonicalOwner : $canonicalOwner::find()
            ->{$draftsQueryMethod}()
            ->draftId($ownerDraftId)
            ->siteId($siteId)
            ->status(null)
            ->one();

        // Get the layout element for the Neo field so we have the correct handle in case it's been overridden
        $field = $fieldsService->getFieldById($fieldId);
        $layoutCustomFields = $draft->getFieldLayout()->getCustomFieldElements();
        $layoutField = array_values(array_filter(
            $layoutCustomFields,
            fn($layoutCustomField) => $layoutCustomField->getField()->uid === $field->uid,
        ))[0];
        $fieldHandle = $layoutField->handle ?? $field->handle;
        $namespace = $request->getBodyParam('namespace', "fields[{$fieldHandle}][blocks]");

        // Get the blocks belonging to the current draft or canonical owner
        $blocks = $draft
            ->getFieldValue($fieldHandle)
            ->status(null)
            ->all();

        foreach ($blocks as $block) {
            $block->useMemoized($blocks);
        }

        $blockIds = array_map(fn($block) => $block->id, $blocks);
        $returnedBlocksData = [];

        foreach ($sortOrder as $i => $blockId) {
            // Ignore new blocks for which we don't yet have saved data
            if (!is_numeric($blockId) && !array_key_exists($i, $blockIds)) {
                continue;
            }

            $blockData = $blocksData[$blockId];

            // For block data with ID `newX`, make sure we get the saved version of the block
            $block = ArrayHelper::firstWhere(
                $blocks,
                'id',
                (int)(is_numeric($blockId) ? $blockId : $blockIds[$i])
            );

            if ($block === null) {
                continue;
            }

            $view = Craft::$app->getView();
            $blockUuid = $blockUuids[$i];
            $blockNamespace = "{$namespace}[uid:{$blockUuid}]";
            $fieldLayout = $block->getFieldLayout();
            $form = $fieldLayout->createForm($block, false, [
                'namespace' => $blockNamespace,
                'registerDeltas' => false,
                'visibleElements' => $blockData['visibleLayoutElements'],
            ]);
            $missingElements = [];
            foreach ($form->tabs as $tab) {
                if (!$tab->getUid()) {
                    continue;
                }

                $elementInfo = [];

                foreach ($tab->elements as [$layoutElement, $isConditional, $elementHtml]) {
                    /** @var FieldLayoutComponent $layoutElement */
                    /** @var bool $isConditional */
                    /** @var string|bool $elementHtml */
                    if ($isConditional) {
                        $thisElementInfo = [
                            'uid' => $layoutElement->uid,
                        ];

                        if ($layoutElement instanceof ChildBlocksUiElement && is_string($elementHtml)) {
                            // So we get '__NEOBLOCK__' in the generated HTML/JS and replace it client-side with
                            // whichever ID is being used there
                            $overrideBlockId = $block->id;
                            $block->id = null;
                            $thisElementInfo['html'] = Neo::$plugin->blocks->replaceChildBlocksUiElementPlaceholder(
                                $elementHtml,
                                $block,
                                $overrideBlockId
                            );
                            $block->id = $overrideBlockId;
                        } else {
                            $thisElementInfo['html'] = $elementHtml;
                        }

                        $elementInfo[] = $thisElementInfo;
                    }
                }

                $missingElements[] = [
                    'uid' => $tab->getUid(),
                    'id' => $tab->getId(),
                    'elements' => $elementInfo,
                ];
            }

            $tabs = $form->tabs;
            if (count($tabs) > 1) {
                $blockHasValidSelectedTab = isset($blockData['selectedTab']) &&
                    !empty(array_filter($tabs, fn($tab) => $tab->layoutTab->uid === $blockData['selectedTab']));
                $selectedTab = $blockHasValidSelectedTab ? $blockData['selectedTab'] : null;
                $tabHtml = $view->namespaceInputs(fn() => $view->renderTemplate('neo/_tabs.twig', [
                    'tabs' => $tabs,
                    'selectedTab' => $selectedTab,
                    'block' => $block,
                ], View::TEMPLATE_MODE_CP), $blockNamespace);
            } else {
                $tabHtml = null;
            }

            $returnedBlocksData[$blockId] = [
                'tabs' => $tabHtml,
                'missingElements' => $missingElements,
                'initialDeltaValues' => $view->getInitialDeltaValues(),
                'headHtml' => $view->getHeadHtml(),
                'bodyHtml' => $view->getBodyHtml(),
            ];
        }

        return $this->asSuccess(data: [
            'blocks' => $returnedBlocksData,
        ]);
    }
}
