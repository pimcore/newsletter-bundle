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

namespace Pimcore\Bundle\NewsletterBundle\Tool;

use Exception;
use InvalidArgumentException;
use Pimcore;
use Pimcore\Bundle\NewsletterBundle\Document\Newsletter\SendingParamContainer;
use Pimcore\Bundle\NewsletterBundle\Event\DocumentEvents;
use Pimcore\Bundle\NewsletterBundle\Model\DataObject\ClassDefinition\Data\NewsletterConfirmed;
use Pimcore\Bundle\NewsletterBundle\Model\Document\Newsletter as NewsletterDocument;
use Pimcore\File;
use Pimcore\Logger;
use Pimcore\Mail;
use Pimcore\Model;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition\Data as ClassDefinitionData;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\Document\Email;
use Pimcore\Tool;
use Pimcore\Tool\DomCrawler;
use Symfony\Component\EventDispatcher\GenericEvent;

class Newsletter
{
    public const SENDING_MODE_BATCH = 'batch';

    public const SENDING_MODE_SINGLE = 'single';

    protected DataObject\ClassDefinition $class;

    /**
     * @throws Exception
     */
    public function __construct(string $classId)
    {
        if (is_numeric($classId)) {
            $class = DataObject\ClassDefinition::getById($classId);
        } else {
            $class = DataObject\ClassDefinition::getByName($classId);
        }

        if (!$class) {
            throw new InvalidArgumentException('No valid class identifier given (class name or ID)');
        }

        if ($class instanceof DataObject\ClassDefinition) {
            $this->setClass($class);
        }
    }

    /**
     * @throws Exception
     */
    public static function prepareMail(
        NewsletterDocument $newsletterDocument,
        SendingParamContainer $sendingContainer = null,
        string $hostUrl = null
    ): Mail {
        $mail = new Mail();
        $mail->setIgnoreDebugMode(true);
        $config = Pimcore::getContainer()->getParameter('pimcore_newsletter');

        if ($config['use_specific']) {
            $mail->init('newsletter', $config);
        }

        if ($hostUrl) {
            $mail->setHostUrl($hostUrl);
        }

        $mail->setDocument($newsletterDocument);

        if ($sendingContainer && $sendingContainer->getParams()) {
            $mail->setParams($sendingContainer->getParams());
        }

        if (trim($newsletterDocument->getPlaintext()) !== '') {
            $mail->text(trim($newsletterDocument->getPlaintext()));
        }

        $contentHTML = $mail->getBodyHtmlRendered();
        $contentText = $mail->getBodyTextRendered();

        // render the document and rewrite the links (if analytics is enabled)
        if ($contentHTML && $newsletterDocument->getEnableTrackingParameters()) {
            $html = new DomCrawler($contentHTML);
            $links = $html->filter('a');
            /** @var \DOMElement $link */
            foreach ($links as $link) {
                if (preg_match('/^(mailto|#)/i', trim($link->getAttribute('href')))) {
                    // No tracking for mailto and hash only links
                    continue;
                }

                $urlParts = parse_url($link->getAttribute('href'));
                $glue = '?';
                $params = sprintf(
                    'utm_source=%s&utm_medium=%s&utm_campaign=%s',
                    $newsletterDocument->getTrackingParameterSource(),
                    $newsletterDocument->getTrackingParameterMedium(),
                    $newsletterDocument->getTrackingParameterName()
                );

                if (isset($urlParts['query'])) {
                    $glue = '&';
                }

                $href = preg_replace('/[#].+$/', '', $link->getAttribute('href')).$glue.$params;

                if (isset($urlParts['fragment'])) {
                    $href .= '#'.$urlParts['fragment'];
                }

                $link->setAttribute('href', $href);
            }
            $contentHTML = $html->html();

            $html->clear();
            unset($html);

            $mail->html($contentHTML);
        }

        $mail->html($contentHTML);
        // Adds the plain text part to the message, that it becomes a multipart email
        $mail->text($contentText);
        $mail->subject($mail->getSubjectRendered());

        return $mail;
    }

    /**
     * @throws Exception
     */
    public static function sendNewsletterDocumentBasedMail(Mail $mail, SendingParamContainer $sendingContainer): void
    {
        $mailAddress = $sendingContainer->getEmail();
        $config = Pimcore::getContainer()->getParameter('pimcore_newsletter');

        if (!self::to_domain_exists($mailAddress)) {
            Logger::err('E-Mail address invalid: ' . self::obfuscateEmail($mailAddress));
            $mailAddress = null;
        }

        if (!empty($mailAddress)) {
            $mail->to($mailAddress);

            $mailer = null;
            // check if newsletter specific mailer is needed
            if ($config['use_specific']) {
                $mail->getHeaders()->addTextHeader('X-Transport', 'pimcore_newsletter');
            }

            $event = new GenericEvent($mail, [
                'mail' => $mail,
                'document' => $mail->getDocument(),
                'sendingContainer' => $sendingContainer,
                'mailer' => $mailer,
            ]);

            Pimcore::getEventDispatcher()->dispatch($event, DocumentEvents::NEWSLETTER_PRE_SEND);
            $mail->sendWithoutRendering($mailer);
            Pimcore::getEventDispatcher()->dispatch($event, DocumentEvents::NEWSLETTER_POST_SEND);

            Logger::info(
                sprintf(
                    'Sent newsletter to: %s [%s]',
                    self::obfuscateEmail($mailAddress),
                    $mail->getDocument() ? $mail->getDocument()->getId() : null
                )
            );
        } else {
            Logger::warn(
                sprintf(
                    'No E-Mail Address given - cannot send mail. [%s]',
                    $mail->getDocument() ? $mail->getDocument()->getId() : null
                )
            );
        }
    }

    protected static function obfuscateEmail(string $email): string
    {
        $offset = strrpos($email, '.');
        $offsetAt = strrpos($email, '@');
        if ($offset !== false && $offsetAt !== false && $offset > $offsetAt) {
            return substr_replace($email, '.xxxx', $offset);
        }

        // if the email address is too broken to be obfuscated, just return it
        return $email;
    }

    protected function getClassName(): string
    {
        return '\\Pimcore\\Model\\DataObject\\' . ucfirst($this->getClass()->getName());
    }

    public function checkParams(array $params): bool
    {
        if (!array_key_exists('email', $params)) {
            return false;
        }

        if (strlen($params['email']) < 6 ||
            !strpos($params['email'], '@') ||
            !strpos($params['email'], '.')) {
            return false;
        }

        return true;
    }

    /**
     * Restricts the subscribe parameters to the data fields of the newsletter class (including localized fields)
     * plus "parentId". Keys are matched case-insensitively and mapped onto the canonical field name.
     * The confirmation field and all element-level settings (id, properties, type, published, ...) are dropped;
     * the confirmation flag can only be set through confirm().
     */
    protected function filterSubscribeParams(array $params): array
    {
        $allowed = ['parentid' => 'parentId'];
        $blocked = ['newsletterconfirmed' => true, 'localizedfields' => true];

        foreach ($this->getClass()->getFieldDefinitions() as $name => $fieldDefinition) {
            if ($fieldDefinition instanceof Localizedfields) {
                foreach ($fieldDefinition->getFieldDefinitions() as $childName => $childDefinition) {
                    $this->addAllowedSubscribeField($allowed, $blocked, (string) $childName, $childDefinition);
                }

                continue;
            }

            $this->addAllowedSubscribeField($allowed, $blocked, (string) $name, $fieldDefinition);
        }

        $filtered = [];
        foreach ($params as $key => $value) {
            $lowerKey = strtolower((string) $key);
            if (isset($blocked[$lowerKey]) || !isset($allowed[$lowerKey])) {
                continue;
            }

            $filtered[$allowed[$lowerKey]] = $value;
        }

        return $filtered;
    }

    /**
     * @param array<string, string> $allowed
     * @param array<string, bool> $blocked
     */
    private function addAllowedSubscribeField(
        array &$allowed,
        array &$blocked,
        string $name,
        ClassDefinitionData $fieldDefinition
    ): void {
        $lowerName = strtolower($name);
        if ($fieldDefinition instanceof NewsletterConfirmed) {
            $blocked[$lowerName] = true;

            return;
        }

        $allowed[$lowerName] = $name;
    }

    /**
     * @throws Exception
     */
    public function subscribe(array $params): DataObject\Concrete
    {
        $params = $this->filterSubscribeParams($params);

        $onlyCreateVersion = false;
        $className = $this->getClassName();
        /** @var DataObject\Concrete $object */
        $object = new $className;

        // check for existing e-mail
        $existingObject = $className::getByEmail($params['email'], 1);
        if ($existingObject) {
            // if there's an existing user with this email address, do not overwrite the contents, but create a new
            // version which will be published as soon as the contact gets verified (token/email)
            $object = $existingObject;
            $onlyCreateVersion = true;
        }

        if (!array_key_exists('email', $params)) {
            throw new InvalidArgumentException("key 'email' is a mandatory parameter");
        }

        $object->setValues($params);

        if (!$object->getParentId()) {
            $object->setParentId(1);
        }

        if (method_exists($object, 'setNewsletterActive')) {
            $object->setNewsletterActive(true);
        }
        $object->setModificationDate(time());
        $object->setUserModification(0);
        $object->setUserOwner(0);
        $object->setPublished(true);
        $object->setKey(File::getValidFilename(uniqid($object->getEmail(), true)));

        if (!$onlyCreateVersion) {
            $object->setCreationDate(time());
            $object->save();
        }

        $object->setProperty('token', 'text', $this->generateToken($object));

        if (!$onlyCreateVersion) {
            $object->save();
        } else {
            $object->saveVersion();
        }

        $this->addNoteOnObject($object, 'subscribe');

        return $object;
    }

    /**
     * @throws Exception
     */
    private function generateToken(DataObject\Concrete $object): string
    {
        $token = base64_encode(json_encode([
            'salt' => bin2hex(random_bytes(32)),
            'email' => $object->getEmail(),
            'id' => $object->getId(),
        ]));

        return str_replace('=', '~', $token); // base64 can contain = which isn't safe in URL's
    }

    /**
     * @throws Exception
     */
    public function sendConfirmationMail(DataObject\Concrete $object, Email $mailDocument, array $params = []): void
    {
        $defaultParameters = [
            'gender' => null,
            'firstname' => null,
            'lastname' => null,
            'email' => null,
            'token' => $object->getProperty('token'),
            'object' => $object,
        ];

        if (method_exists($object, 'getGender')) {
            $defaultParameters['gender'] = $object->getGender();
        }

        if (method_exists($object, 'getFirstname')) {
            $defaultParameters['firstname'] = $object->getFirstname();
        }

        if (method_exists($object, 'getLastname')) {
            $defaultParameters['lastname'] = $object->getLastname();
        }

        if (method_exists($object, 'getEmail')) {
            $defaultParameters['email'] = $object->getEmail();
        }

        $params = array_merge($defaultParameters, $params);

        $mail = new Mail();
        $mail->addTo($params['email']);
        $mail->setDocument($mailDocument);
        $mail->setParams($params);
        $mail->send();
    }

    public function getObjectByToken(string $token): ?DataObject\Concrete
    {
        $originalToken = $token;
        $token = str_replace('~', '=', $token); // base64 can contain = which isn't safe in URL's

        $decoded = base64_decode($token, true);
        if ($decoded === false) {
            return null;
        }

        $data = json_decode($decoded, true);
        if (!is_array($data) || !isset($data['id'], $data['email']) || !is_numeric($data['id'])) {
            return null;
        }

        $object = DataObject\Concrete::getById((int) $data['id']);
        if ($object instanceof DataObject\Concrete) {
            if ($version = $object->getLatestVersion()) {
                $object = $version->getData();
            }

            $storedToken = $object->getProperty('token');
            if (is_string($storedToken)
                && hash_equals($storedToken, $originalToken)
                && $object->getEmail() === $data['email']
            ) {
                return $object;
            }
        }

        return null;
    }

    /**
     * @throws Exception
     */
    public function confirm(string $token): bool
    {
        $object = $this->getObjectByToken($token);
        if ($object) {
            if ($version = $object->getLatestVersion()) {
                $object = $version->getData();
                $object->setPublished(true);
            }

            if (method_exists($object, 'setNewsletterConfirmed')) {
                $object->setNewsletterConfirmed(true);
            }
            $object->save();

            $this->addNoteOnObject($object, 'confirm');

            return true;
        }

        return false;
    }

    /**
     * @throws Exception
     */
    public function unsubscribeByToken(string $token): bool
    {
        $object = $this->getObjectByToken($token);

        if ($object) {
            return $this->unsubscribe($object);
        }

        return false;
    }

    /**
     * @throws Exception
     */
    public function unsubscribeByEmail(string $email): bool
    {
        $className = $this->getClassName();
        $objects = $className::getByEmail($email);
        if (count($objects)) {
            foreach ($objects as $object) {
                $this->unsubscribe($object);
            }

            return true;
        }

        return false;
    }

    /**
     * @throws Exception
     */
    public function unsubscribe(DataObject\Concrete $object): bool
    {
        if (method_exists($object, 'setNewsletterActive')) {
            $object->setNewsletterActive(false);
        }
        $object->save();

        $this->addNoteOnObject($object, 'unsubscribe');

        return true;
    }

    public function addNoteOnObject(DataObject\Concrete $object, string $title): void
    {
        $note = new Model\Element\Note();
        $note->setElement($object);
        $note->setDate(time());
        $note->setType('newsletter');
        $note->setTitle($title);
        $note->setUser(0);
        $note->setData([
            'ip' => [
                'type' => 'text',
                'data' => Tool::getClientIp(),
            ],
        ]);
        $note->save();
    }

    /**
     * Checks if e-mail address already
     * exists in the database.
     */
    public function isEmailExists(array $params): bool
    {
        $className = $this->getClassName();
        $existingObject = $className::getByEmail($params['email'], 1);
        if ($existingObject) {
            return true;
        }

        return false;
    }

    public function setClass(DataObject\ClassDefinition $class): void
    {
        $this->class = $class;
    }

    public function getClass(): DataObject\ClassDefinition
    {
        return $this->class;
    }

    /**
     * Checks if domain of email has a MX record
     */
    public static function to_domain_exists(string $email): bool
    {
        if (!str_contains($email, '@')) {
            return false;
        }

        [, $domain] = explode('@', $email);

        return checkdnsrr($domain, 'MX');
    }
}
