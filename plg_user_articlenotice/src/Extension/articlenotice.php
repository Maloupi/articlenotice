<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  User.articlenotice
 * @since       1.0.0
 */

namespace Joomla\Plugin\User\Articlenotice\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Event\User\AfterSaveEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Registry\Registry;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\CMS\Event\Model\PrepareFormEvent;

/** Adds and persists the article-notification preference in Joomla user profiles */
final class Articlenotice extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onContentPrepareForm' => 'onContentPrepareForm',
            'onContentPrepareData' => 'onContentPrepareData',
            'onUserAfterSave'      => 'onUserAfterSave',
        ];
    }

    private function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    /** Read the default for users without an explicit preference from the System plugin */
    private function defaultSubscription(): string
    {
        $plugin = PluginHelper::getPlugin('system', 'articlenotice');
        $params = new Registry();
        $params->loadString((string) ($plugin->params ?? '{}'));

        return (int) $params->get('default_subscription', 1) === 1 ? '1' : '0';
    }

    /** Add the preference field to frontend and administrator user forms */
    public function onContentPrepareForm(PrepareFormEvent $event): void
    {
        $form = $event->getForm();

         if (!in_array($form->getName(), [
                                            'com_users.profile',
                                            'com_users.user',
                                            'com_users.registration',
                                            'com_admin.profile',
                                        ], true)) {
            return;
        }

        $formPath = dirname(__DIR__, 2) . '/forms/profile.xml';

        if (is_file($formPath)) {
            $form->loadFile($formPath, false);
        }
    }

    /** Populate the field using the administrator-configured default when no value exists */
    public function onContentPrepareData(EventInterface $event): void
    {
        $args = $event->getArguments();
        $context = (string) ($args['context'] ?? '');
        $data = $args['data'] ?? null;

        if (!in_array($context, ['com_users.profile', 'com_users.user'], true)) {
            return;
        }

        if (!is_object($data) && !is_array($data)) {
            return;
        }

        $userId = is_array($data) ? (int) ($data['id'] ?? 0) : (int) ($data->id ?? 0);

        if ($userId < 1) {
            return;
        }

        $db = $this->db();
        $query = $db->getQuery(true)
            ->select($db->quoteName('profile_value'))
            ->from($db->quoteName('#__user_profiles'))
            ->where($db->quoteName('user_id') . ' = ' . $userId)
            ->where($db->quoteName('profile_key') . ' = ' . $db->quote('articlenotice.enabled'));

        $db->setQuery($query);
        $savedValue = $db->loadResult();

        $enabled = ($savedValue === null || $savedValue === '')
            ? $this->defaultSubscription()
            : ($savedValue === '1' ? '1' : '0');

        if (is_array($data)) {
            if (!isset($data['profile']) || !is_array($data['profile'])) {
                $data['profile'] = [];
            }

            $data['profile']['enabled'] = $enabled;
            $event->setArgument('data', $data);
            return;
        }

        if (!isset($data->profile) || !is_object($data->profile)) {
            $data->profile = new \stdClass();
        }

        $data->profile->enabled = $enabled;
    }

    /** Persist the submitted preference after Joomla has successfully saved the user */
    public function onUserAfterSave(AfterSaveEvent $event): void
    {
        if (!$event->getSavingResult()) {
            return;
        }

        $userData = $event->getUser();
        $userId = (int) ($userData['id'] ?? 0);

        if ($userId < 1) {
            return;
        }

        $profile = $userData['profile'] ?? null;
        $hasSubmittedPreference = is_array($profile) && array_key_exists('enabled', $profile);

        if ($hasSubmittedPreference) {
            $rawValue = $profile['enabled'];
            $enabled = in_array(strtolower((string) $rawValue), ['1', 'on', 'true'], true) ? '1' : '0';
        } elseif ($event->getIsNew()) {
            // New accounts inherit the administrator-configured default.
            $enabled = $this->defaultSubscription();
        } else {
            // Do not reset a saved choice when another user-edit screen omits this field.
            return;
        }

        $db = $this->db();

        try {
            $db->transactionStart();

            $delete = $db->getQuery(true)
                ->delete($db->quoteName('#__user_profiles'))
                ->where($db->quoteName('user_id') . ' = ' . $userId)
                ->where($db->quoteName('profile_key') . ' = ' . $db->quote('articlenotice.enabled'));

            $db->setQuery($delete)->execute();

            $insert = $db->getQuery(true)
                ->insert($db->quoteName('#__user_profiles'))
                ->columns([
                    $db->quoteName('user_id'),
                    $db->quoteName('profile_key'),
                    $db->quoteName('profile_value'),
                    $db->quoteName('ordering'),
                ])
                ->values(
                    $userId . ', '
                    . $db->quote('articlenotice.enabled') . ', '
                    . $db->quote($enabled) . ', 1'
                );

            $db->setQuery($insert)->execute();
            $db->transactionCommit();
        } catch (\Throwable $exception) {
            try {
                $db->transactionRollback();
            } catch (\Throwable $rollbackException) {
                // Keep the original persistence error as the primary diagnostic.
            }

            Log::add(
                'Articlenotice: unable to save notification preference for user '
                . $userId . ': ' . $exception->getMessage(),
                Log::ERROR,
                'plg_user_articlenotice'
            );
        }
    }
}
