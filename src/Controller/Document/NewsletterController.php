<?php
declare(strict_types=1);

/**
 * Pimcore
 *
 * This source file is available under two different licenses:
 * - GNU General Public License version 3 (GPLv3)
 * - Pimcore Commercial License (PCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (http://www.pimcore.org)
 *  @license    http://www.pimcore.org/license     GPLv3 and PCL
 */

namespace Pimcore\Bundle\NewsletterBundle\Controller\Document;

use Exception;
use Pimcore;
use Pimcore\Bundle\AdminBundle\Controller\Admin\Document\DocumentControllerBase;
use Pimcore\Bundle\CustomReportsBundle\Tool\Config;
use Pimcore\Bundle\NewsletterBundle\Document\Newsletter\AddressSourceAdapterFactoryInterface;
use Pimcore\Bundle\NewsletterBundle\Model\DataObject\ClassDefinition\Data\NewsletterActive;
use Pimcore\Bundle\NewsletterBundle\Model\DataObject\ClassDefinition\Data\NewsletterConfirmed;
use Pimcore\Bundle\NewsletterBundle\Model\Document\Newsletter;
use Pimcore\Bundle\NewsletterBundle\Tool\Newsletter as NewsletterTool;
use Pimcore\Model\DataObject\ClassDefinition\Data\Email;
use Pimcore\Model\DataObject\ClassDefinition\Listing;
use Pimcore\Model\Document;
use Pimcore\Model\Element;
use Pimcore\Model\Tool\TmpStore;
use Pimcore\Model\User;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Annotation\Route;

/**
 * @Route("/newsletter", name="pimcore_bundle_newsletter_document_newsletter_")
 *
 * @internal
 */
class NewsletterController extends DocumentControllerBase
{
    /**
     * @Route("/get-data-by-id", name="getdatabyid", methods={"GET"})
     *
     * @throws Exception
     */
    public function getDataByIdAction(Request $request): JsonResponse
    {
        $this->checkPermission('newsletters');

        $email = Newsletter::getById($request->query->getInt('id'));

        if (!$email) {
            throw $this->createNotFoundException('Document not found');
        }

        if (($lock = $this->checkForLock($email, $request->getSession()->getId())) instanceof JsonResponse) {
            return $lock;
        }

        $email = clone $email;
        $draftVersion = null;
        $email = $this->getLatestVersion($email, $draftVersion);

        $versions = Element\Service::getSafeVersionInfo($email->getVersions());
        $email->setVersions(array_splice($versions, -1, 1));
        $email->setParent(null);

        // unset useless data
        $email->setEditables(null);
        $email->setChildren(null);

        $data = $email->getObjectVars();
        $data['locked'] = $email->isLocked();

        $this->addTranslationsData($email, $data);
        $this->minimizeProperties($email, $data);
        $this->populateUsersNames($email, $data);

        $data['url'] = $email->getUrl();

        return $this->preSendDataActions($data, $email, $draftVersion);
    }

    /**
     * @Route("/save", name="save", methods={"PUT", "POST"})
     *
     * @throws Exception
     */
    public function saveAction(Request $request): JsonResponse
    {
        $this->checkPermission('newsletters');

        $page = Newsletter::getById($request->request->getInt('id'));
        if (!$page) {
            throw $this->createNotFoundException('Document not found');
        }

        [$task, $page, $version] = $this->saveDocument($page, $request);
        $this->saveToSession($page, $request->getSession());

        if ($task === self::TASK_PUBLISH || $task === self::TASK_UNPUBLISH) {
            $treeData = $this->getTreeNodeConfig($page);

            return $this->adminJson([
                'success' => true,
                'data' => [
                    'versionDate' => $page->getModificationDate(),
                    'versionCount' => $page->getVersionCount(),
                ],
                'treeData' => $treeData,
            ]);
        }

        $draftData = [];
        if ($version) {
            $draftData = [
                'id' => $version->getId(),
                'modificationDate' => $version->getDate(),
                'isAutoSave' => $version->isAutoSave(),
            ];
        }

        return $this->adminJson(['success' => true, 'draft' => $draftData]);
    }

    protected function setValuesToDocument(Request $request, Document $document): void
    {
        $this->addSettingsToDocument($request, $document);
        $this->addDataToDocument($request, $document);
        $this->addPropertiesToDocument($request, $document);

        // plaintext
        if ($request->request->getString('plaintext')) {
            $plaintext = $this->decodeJson($request->request->getString('plaintext'));
            $document->setValues($plaintext);
        }
    }

    /**
     * @Route("/checksql", name="checksql", methods={"POST"})
     */
    public function checksqlAction(Request $request): JsonResponse
    {
        $this->checkPermission('newsletters');
        $this->denySqlFilterForNonAdmin($request->request->getString('objectFilterSQL'));

        $count = 0;
        $success = false;

        try {
            if ($class = $request->request->get('class')) {
                $className = '\\Pimcore\\Model\\DataObject\\' . ucfirst($class) . '\\Listing';
                /** @var Pimcore\Model\DataObject\Listing $list */
                $list = new $className();

                $conditions = ['(newsletterActive = 1 AND newsletterConfirmed = 1)'];
                if ($request->request->getString('objectFilterSQL')) {
                    $conditions[] = $request->request->getString('objectFilterSQL');
                }
                $list->setCondition(implode(' AND ', $conditions));

                // Use getDao(), because AbstractModel::__call() method generates error log entries
                $count = $list->getDao()->getTotalCount();
                $success = true;
            }
        } catch (Exception) {
        }

        return $this->adminJson([
            'count' => $count,
            'success' => $success,
        ]);
    }

    /**
     * @Route("/get-available-classes", name="getavailableclasses", methods={"GET"})
     */
    public function getAvailableClassesAction(): JsonResponse
    {
        $this->checkPermission('newsletters');

        $classList = new Listing();

        $availableClasses = [];
        foreach ($classList->load() as $class) {
            $fieldCount = 0;
            foreach ($class->getFieldDefinitions() as $fd) {
                if ($fd instanceof NewsletterActive ||
                    $fd instanceof NewsletterConfirmed ||
                    $fd instanceof Email) {
                    $fieldCount++;
                }
            }

            if ($fieldCount >= 3) {
                $availableClasses[] = ['name' => $class->getName()];
            }
        }

        return $this->adminJson(['data' => $availableClasses]);
    }

    /**
     * @Route("/get-available-reports", name="getavailablereports", methods={"GET"})
     */
    public function getAvailableReportsAction(Request $request): JsonResponse
    {
        $this->checkPermission('newsletters');
        $this->checkPermission('reports');

        $task = $request->query->getString('task');

        if ($task === 'list') {
            $reportList = Config::getReportsList();

            $availableReports = [];
            foreach ($reportList as $report) {
                $reportConfig = Config::getByName((string) $report['id']);
                if (!$reportConfig instanceof Config || !$this->isReportAllowedForUser($reportConfig)) {
                    continue;
                }
                $availableReports[] = ['id' => $report['id'], 'text' => $report['text']];
            }

            return $this->adminJson(['data' => $availableReports]);
        }

        if ($task === 'fieldNames') {
            $reportId = $request->query->getString('reportId');
            $report = Config::getByName($reportId);
            if ($report !== null && !$this->isReportAllowedForUser($report)) {
                throw new AccessDeniedHttpException('Access to the custom report is not allowed.');
            }
            $columnConfiguration = $report !== null ? $report->getColumnConfiguration() : [];

            $availableColumns = [];
            foreach ($columnConfiguration as $column) {
                if ($column['display']) {
                    $availableColumns[] = ['name' => $column['name']];
                }
            }

            return $this->adminJson(['data' => $availableColumns]);
        }

        return $this->adminJson(['success' => false]);
    }

    /**
     * @Route("/get-send-status", name="getsendstatus", methods={"GET"})
     */
    public function getSendStatusAction(Request $request): JsonResponse
    {
        $this->checkPermission('newsletters');

        $document = Newsletter::getById($request->query->getInt('id'));
        if (!$document) {
            throw $this->createNotFoundException('Newsletter not found');
        }
        $this->denyDocumentAccess($document, 'view');
        $data = TmpStore::get($document->getTmpStoreId());

        return $this->adminJson([
            'data' => $data ? $data->getData() : null,
            'success' => true,
        ]);
    }

    /**
     * @Route("/stop-send", name="stopsend", methods={"POST"})
     */
    public function stopSendAction(Request $request): JsonResponse
    {
        $this->checkPermission('newsletters');

        $document = Newsletter::getById($request->request->getInt('id'));
        if (!$document) {
            throw $this->createNotFoundException('Newsletter not found');
        }
        $this->denyDocumentAccess($document, 'publish');
        TmpStore::delete($document->getTmpStoreId());

        return $this->adminJson([
            'success' => true,
        ]);
    }

    /**
     * @Route("/send", name="send", methods={"POST"})
     *
     * @throws Exception
     */
    public function sendAction(Request $request, MessageBusInterface $messengerBusPimcoreCore): JsonResponse
    {
        $this->checkPermission('newsletters');

        $document = Newsletter::getById($request->request->getInt('id'));
        if (!$document) {
            throw $this->createNotFoundException('Newsletter not found');
        }
        $this->denyDocumentAccess($document, 'publish');

        if (TmpStore::get($document->getTmpStoreId())) {
            throw new RuntimeException('Newsletter sending already in progress, need to finish first.');
        }

        $adapterParams = json_decode($request->request->getString('adapterParams'), true);
        $this->denyAdapterSqlFilterForNonAdmin($adapterParams);
        $this->denyReportAccess($request->request->getString('addressAdapterName'), $adapterParams);

        TmpStore::add($document->getTmpStoreId(), [
            'documentId' => $document->getId(),
            'addressSourceAdapterName' => $request->request->getString('addressAdapterName'),
            'adapterParams' => $adapterParams,
            'inProgress' => false,
            'progress' => 0,
        ], 'newsletter');

        $messengerBusPimcoreCore->dispatch(
            new Pimcore\Bundle\NewsletterBundle\Messenger\SendNewsletterMessage($document->getTmpStoreId(), \Pimcore\Tool::getHostUrl())
        );

        return $this->adminJson(['success' => true]);
    }

    /**
     * @Route("/calculate", name="calculate", methods={"POST"})
     */
    public function calculateAction(Request $request): JsonResponse
    {
        $this->checkPermission('newsletters');

        $document = Newsletter::getById($request->request->getInt('id'));
        if (!$document) {
            throw $this->createNotFoundException('Newsletter not found');
        }
        $this->denyDocumentAccess($document, 'view');

        $addressSourceAdapterName = $request->request->getString('addressAdapterName');
        $adapterParams = json_decode($request->request->getString('adapterParams'), true);
        $this->denyAdapterSqlFilterForNonAdmin($adapterParams);
        $this->denyReportAccess($addressSourceAdapterName, $adapterParams);
        $serviceLocator = \Pimcore::getContainer()->get('pimcore_newsletter.address_source_adapter.factories');

        if (!$serviceLocator->has($addressSourceAdapterName)) {
            $msg = sprintf(
                'Cannot send newsletters because Address Source Adapter with identifier %s could not be found',
                $addressSourceAdapterName
            );

            return $this->adminJson(['success' => false, 'count' => '0', 'message' => $msg]);
        }

        /** @var AddressSourceAdapterFactoryInterface $addressAdapterFactory */
        $addressAdapterFactory = $serviceLocator->get($addressSourceAdapterName);
        $addressAdapter = $addressAdapterFactory->create($adapterParams);

        return $this->adminJson(['success' => true, 'count' => $addressAdapter->getTotalRecordCount()]);
    }

    /**
     * @Route("/send-test", name="sendtest", methods={"POST"})
     *
     * @throws Exception
     */
    public function sendTestAction(Request $request): JsonResponse
    {
        $this->checkPermission('newsletters');

        $document = Newsletter::getById($request->request->getInt('id'));
        if (!$document) {
            throw $this->createNotFoundException('Newsletter not found');
        }
        $this->denyDocumentAccess($document, 'view');
        $addressSourceAdapterName = $request->request->getString('addressAdapterName');
        $adapterParams = json_decode($request->request->getString('adapterParams'), true);
        $this->denyAdapterSqlFilterForNonAdmin($adapterParams);
        $this->denyReportAccess($addressSourceAdapterName, $adapterParams);
        $testMailAddress = $request->request->getString('testMailAddress');

        if (empty($testMailAddress)) {
            return $this->adminJson([
                'success' => false,
                'message' => 'Please provide a valid email address to send test newsletter',
            ]);
        }

        $serviceLocator = \Pimcore::getContainer()->get('pimcore_newsletter.address_source_adapter.factories');

        if (!$serviceLocator->has($addressSourceAdapterName)) {
            return $this->adminJson([
                'success' => false,
                'error' => sprintf(
                    'Cannot send newsletters because Address Source Adapter with identifier %s could not be found',
                    $addressSourceAdapterName
                ),
            ]);
        }

        /** @var AddressSourceAdapterFactoryInterface $addressAdapterFactory */
        $addressAdapterFactory = $serviceLocator->get($addressSourceAdapterName);
        $addressAdapter = $addressAdapterFactory->create($adapterParams);

        $sendingContainer = $addressAdapter->getParamsForTestSending($testMailAddress);

        try {
            $mail = NewsletterTool::prepareMail($document, $sendingContainer);
            NewsletterTool::sendNewsletterDocumentBasedMail($mail, $sendingContainer);
        } catch (\Exception $e) {
            return $this->adminJson([
                'success' => false,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->adminJson(['success' => true]);
    }

    /**
     * SQL filters are restricted to administrators.
     *
     * @throws AccessDeniedHttpException
     */
    private function denySqlFilterForNonAdmin(string $filter): void
    {
        if ($filter) {
            $this->denyNonAdmin();
        }
    }

    /**
     * @throws AccessDeniedHttpException
     */
    private function denyNonAdmin(): void
    {
        $user = $this->getAdminUser();
        if ($user === null || !$user->isAdmin()) {
            throw new AccessDeniedHttpException('SQL filters may only be used by administrators.');
        }
    }

    /**
     * @throws AccessDeniedHttpException
     */
    private function denyAdapterSqlFilterForNonAdmin(mixed $adapterParams): void
    {
        if (!is_array($adapterParams)) {
            return;
        }

        foreach (['condition', 'objectFilterSQL'] as $key) {
            if ((bool) ($adapterParams[$key] ?? null)) {
                $this->denyNonAdmin();
            }
        }
    }

    /**
     * @throws AccessDeniedHttpException
     */
    private function denyDocumentAccess(Newsletter $document, string $permission): void
    {
        if (!$document->isAllowed($permission)) {
            throw new AccessDeniedHttpException(
                sprintf('Missing permission "%s" on newsletter document %d.', $permission, (int) $document->getId())
            );
        }
    }

    /**
     * Custom reports used as address source require the `reports` permission
     * and the report has to be shared with the current user.
     *
     * @throws AccessDeniedHttpException
     */
    private function denyReportAccess(string $addressSourceAdapterName, mixed $adapterParams): void
    {
        $hasReportId = is_array($adapterParams) && array_key_exists('reportId', $adapterParams);
        if ($addressSourceAdapterName !== 'reportAdapter' && !$hasReportId) {
            return;
        }

        $this->checkPermission('reports');

        $reportId = $hasReportId ? $adapterParams['reportId'] : null;
        if (!is_string($reportId) || $reportId === '') {
            throw new AccessDeniedHttpException('Access to the custom report is not allowed.');
        }

        $report = Config::getByName($reportId);
        if (!$report instanceof Config || !$this->isReportAllowedForUser($report)) {
            throw new AccessDeniedHttpException('Access to the custom report is not allowed.');
        }
    }

    private function isReportAllowedForUser(Config $report): bool
    {
        $user = $this->getAdminUser();
        if (!$user instanceof User) {
            return false;
        }

        if ($user->isAdmin() || $report->getShareGlobally()) {
            return true;
        }

        $sharedUserIds = array_map('intval', $report->getSharedUserIds());
        if (in_array((int) $user->getId(), $sharedUserIds, true)) {
            return true;
        }

        $sharedRoleIds = array_map('intval', $report->getSharedRoleIds());

        return array_intersect(array_map('intval', $user->getRoles()), $sharedRoleIds) !== [];
    }
}
