<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.articlenotice
 * @since       1.0.0
 */

namespace Joomla\Plugin\System\Articlenotice\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Mail\MailerFactoryInterface;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;

/**
 * Sends an email to subscribed users when an article becomes published
 */
final class Articlenotice extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    /** @var array<int, int|null> Previous article states, keyed by article ID */
    private array $previousStates = [];

    public static function getSubscribedEvents(): array
    {
        return [
            'onContentBeforeSave'  => 'beforeArticleSave',
            'onContentAfterSave'   => 'afterArticleSave',
            'onContentChangeState' => 'afterArticleStateChange',
            'onAfterRoute'         => 'handleUnsubscribeRequest',
        ];
    }

    /**
     * Process a signed unsubscribe link from an email
     * The signature is derived from Joomla's site secret and the user ID
     */
    public function handleUnsubscribeRequest(EventInterface $event): void
    {
        $app = Factory::getApplication();
        $input = $app->getInput();

        if (!$input->getInt('articlenotice_unsubscribe', 0)) {
            return;
        }

        $userId = $input->getInt('uid', 0);
        $token = $input->getCmd('token', '');
        $secret = (string) $app->get('secret', '');

        $valid = $userId > 0 && $secret !== '' && preg_match('/^[a-f0-9]{64}$/', $token)
            && hash_equals(hash_hmac('sha256', (string) $userId, $secret), $token);

        if ($valid) {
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
                        . $db->quote('0') . ', 1'
                    );

                $db->setQuery($insert)->execute();
                $db->transactionCommit();

                $app->enqueueMessage(Text::_('PLG_SYSTEM_ARTICLENOTICE_UNSUBSCRIBE_SUCCESS'), 'message');
            } catch (\Throwable $exception) {
                try {
                    $db->transactionRollback();
                } catch (\Throwable $rollbackException) {}

                Log::add(
                    'Articlenotice: unsubscribe failed for user ' . $userId . ': ' . $exception->getMessage(),
                    Log::ERROR,
                    'plg_system_articlenotice'
                );
                $app->enqueueMessage(Text::_('PLG_SYSTEM_ARTICLENOTICE_UNSUBSCRIBE_ERROR'), 'error');
            }
        } else {
            $app->enqueueMessage(Text::_('PLG_SYSTEM_ARTICLENOTICE_UNSUBSCRIBE_INVALID'), 'error');
        }

        $app->redirect(Uri::root(), 303);
        $app->close();
    }

    private function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    /** Remember the database state before an existing article is saved */
    public function beforeArticleSave(EventInterface $event): void
    {
        $args = $event->getArguments();

        if (($args['context'] ?? '') !== 'com_content.article') {
            return;
        }

        $item = $args['subject'] ?? $args['item'] ?? null;

        if (!is_object($item) || empty($item->id)) {
            return;
        }

        $db = $this->db();

        $query = $db->getQuery(true)
            ->select($db->quoteName('state'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = ' . (int) $item->id);

        $db->setQuery($query);
        $state = $db->loadResult();

        $this->previousStates[(int) $item->id] = $state === null ? null : (int) $state;
    }

    /** Notify when a newly created or previously unpublished article is saved as published */
    public function afterArticleSave(EventInterface $event): void
    {
        $args = $event->getArguments();

        if (($args['context'] ?? '') !== 'com_content.article') {
            return;
        }

        $item = $args['subject'] ?? $args['item'] ?? null;

        if (!is_object($item) || empty($item->id)) {
            return;
        }

        $id       = (int) $item->id;
        $isNew    = (bool) ($args['isNew'] ?? false);
        $previous = $this->previousStates[$id] ?? null;
        unset($this->previousStates[$id]);

        if ((int) ($item->state ?? 0) !== 1) {
            return;
        }

        if ($isNew || $previous !== 1) {
            $this->notifyArticle($id);
        }
    }

    /** Handle publication from the article list, including batch state changes */
    public function afterArticleStateChange(EventInterface $event): void
    {
        $args = $event->getArguments();

        if (($args['context'] ?? '') !== 'com_content.article' || (int) ($args['value'] ?? 0) !== 1) {
            return;
        }

        foreach ((array) ($args['pks'] ?? []) as $id) {
            $id = (int) $id;

            if ($id > 0) {
                $this->notifyArticle($id);
            }
        }
    }

    /**
     * Serialize notification processing for one article.
     * GET_LOCK prevents two concurrent requests from selecting and mailing the
     * same recipients before either request has recorded the successful send.
     */
    private function notifyArticle(int $id): void
    {
        $db = $this->db();
        $lockName = 'articlenotice_' . $id;
        $lockKey = sprintf('%u', crc32($lockName));
        $driverName = method_exists($db, 'getName') ? $db->getName() : 'mysqli';
        $isPostgresql = $driverName === 'pgsql';
        $lockAcquired = false;

        try {
            //Articles already notified should not send notifications again
            $legacyQuery = $db->getQuery(true)
                ->select('article_id')
                ->from($db->quoteName('#__articlenotice_legacy_articles'))
                ->where($db->quoteName('article_id') . ' = ' . (int) $id);

            $db->setQuery($legacyQuery);

            if ($db->loadResult() !== null) {
                return;
            }

            if ($isPostgresql) {
                $db->setQuery('SELECT pg_try_advisory_lock(' . $lockKey . ')');
                $lockAcquired = in_array($db->loadResult(), [true, 1, '1', 't', 'true'], true);
            } else {
                $db->setQuery('SELECT GET_LOCK(' . $db->quote($lockName) . ', 0)');
                $lockAcquired = (int) $db->loadResult() === 1;
            }

            if (!$lockAcquired) {
                return;
            }

            $this->sendArticleNotifications($id);

            //Mark this article as notified so no future notifications can be sent
            $this->markArticleAsProcessed($id);
        } catch (\Throwable $exception) {
            Log::add(
                'Articlenotice: notification processing failed for article ' . $id . ': ' . $exception->getMessage(),
                Log::ERROR,
                'plg_system_articlenotice'
            );
        } finally {
            if ($lockAcquired) {
                try {
                    if ($isPostgresql) {
                        $db->setQuery('SELECT pg_advisory_unlock(' . $lockKey . ')')->loadResult();
                    } else {
                        $db->setQuery('SELECT RELEASE_LOCK(' . $db->quote($lockName) . ')')->loadResult();
                    }
                } catch (\Throwable $exception) {
                    Log::add(
                        'Articlenotice: unable to release notification lock for article ' . $id . ': ' . $exception->getMessage(),
                        Log::WARNING,
                        'plg_system_articlenotice'
                    );
                }
            }
        }
    }

    /** Mark an article as already notified so no future notifications will be sent */
    private function markArticleAsProcessed(int $id): void
    {
        $db = $this->db();
        $driverName = method_exists($db, 'getName') ? $db->getName() : 'mysqli';
        $isPostgresql = $driverName === 'pgsql';

        $table = $db->quoteName('#__articlenotice_legacy_articles');
        $articleId = (int) $id;
        $markedAt = $db->quote(gmdate('Y-m-d H:i:s'));

        if ($isPostgresql) {
            $sql = 'INSERT INTO ' . $table
                . ' (' . $db->quoteName('article_id') . ', ' . $db->quoteName('marked_at') . ')'
                . ' VALUES (' . $articleId . ', ' . $markedAt . ')'
                . ' ON CONFLICT (' . $db->quoteName('article_id') . ') DO NOTHING';
        } else {
            $sql = 'INSERT IGNORE INTO ' . $table
                . ' (' . $db->quoteName('article_id') . ', ' . $db->quoteName('marked_at') . ')'
                . ' VALUES (' . $articleId . ', ' . $markedAt . ')';
        }

        $db->setQuery($sql)->execute();
    }

    /** Load the article, select eligible users and send the messages */
    private function sendArticleNotifications(int $id): void
    {
        $db = $this->db();
        $now = $db->quote(gmdate('Y-m-d H:i:s'));

        $query = $db->getQuery(true)
            ->select([
                'a.id',
                'a.title',
                'a.alias',
                'a.catid',
                'a.introtext',
                'a.images',
                'a.state',
                'a.publish_up',
                'a.publish_down',
                'a.language',
                'a.access',
                'c.alias AS category_alias',
                'c.access AS category_access',
            ])
            ->from($db->quoteName('#__content', 'a'))
            ->join(
                'LEFT',
                $db->quoteName('#__categories', 'c') . ' ON c.id = a.catid'
            )
            ->where('a.id = ' . $id)
            ->where('a.state = 1')
            ->where(
                '(a.publish_up IS NULL OR a.publish_up = ' . $db->quote($db->getNullDate())
                . ' OR a.publish_up <= ' . $now . ')'
            )
            ->where(
                '(a.publish_down IS NULL OR a.publish_down = ' . $db->quote($db->getNullDate())
                . ' OR a.publish_down >= ' . $now . ')'
            );

        $db->setQuery($query);
        $article = $db->loadObject();

        if (!$article || $article->category_access === null) {
            return;
        }

        // An empty category selection means all categories
        $rawCategories = $this->params->get('categories', []);

        if (is_string($rawCategories)) {
            $rawCategories = array_filter(array_map('trim', explode(',', $rawCategories)), 'strlen');
        }

        $categories = array_map('intval', (array) $rawCategories);

        if ($categories && !in_array((int) $article->catid, $categories, true)) {
            return;
        }

        // Build mail
        $intro = strip_tags(
            html_entity_decode($article->introtext ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')
        );
        $intro = trim((string) preg_replace('/\s+/u', ' ', $intro));
        $excerpt = mb_substr($intro, 0, 500, 'UTF-8');

        if (mb_strlen($intro, 'UTF-8') > 500) {
            $excerpt .= '…';
        }

        $images = json_decode($article->images ?? '{}', true);
        $imagePath = is_array($images) ? trim((string) ($images['image_intro'] ?? '')) : '';
        $imageUrl = '';

        if ($imagePath !== '' && preg_match('~^https?://~i', $imagePath)) {
            $imageUrl = $imagePath;
        } elseif ($imagePath !== '' && !str_starts_with($imagePath, '//')) {
            $imageUrl = Uri::root() . ltrim($imagePath, '/');
        }

        $imageAlt = is_array($images) ? (string) ($images['image_intro_alt'] ?? '') : '';
        if ($imageAlt === '') {
            $imageAlt = (string) $article->title;
        }

        $url = Uri::root() . Route::_('index.php?option=com_content&view=article&id='
            . (int) $article->id . ':' . $article->alias . '&catid=' . (int) $article->catid, false);

        $title = htmlspecialchars((string) $article->title, ENT_QUOTES, 'UTF-8');
        $body = '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;">';
        $body .= '<h2 style="font-size:22px;">' . $title . '</h2>';

        if ($imageUrl !== '') {
            $body .= '<p style="margin:16px 0;"><img src="'
                . htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') . '" alt="'
                . htmlspecialchars($imageAlt, ENT_QUOTES, 'UTF-8')
                . '" width="240" style="display:block;width:100%;max-width:240px;height:auto;border:0;"></p>';
        }

        $body .= '<p style="font-size:15px;line-height:1.6;">'
            . nl2br(htmlspecialchars($excerpt, ENT_QUOTES, 'UTF-8')) . '</p>';
        $body .= '<p style="margin-top:20px;"><a href="'
            . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
            . '" style="display:inline-block;padding:10px 16px;background:#2457a7;color:#fff;text-decoration:none;">'
            . Text::_('PLG_SYSTEM_ARTICLENOTICE_READ_COMPLETE_ARTICLE') . '</a></p>';

        // Get list of users who should receive mail notification
        $subscribeByDefault = (int) $this->params->get('default_subscription', 1) === 1;
        $preferenceCondition = $subscribeByDefault
            ? '(' . $db->quoteName('up.profile_value') . ' IS NULL OR '
                . $db->quoteName('up.profile_value') . ' IN (' . $db->quote('') . ', ' . $db->quote('1') . '))'
            : $db->quoteName('up.profile_value') . ' = ' . $db->quote('1');

        $usersQuery = $db->getQuery(true)
            ->select(['u.id', 'u.email', 'u.name'])
            ->from($db->quoteName('#__users', 'u'))
            ->join(
                'LEFT',
                $db->quoteName('#__user_profiles', 'up')
                . ' ON ' . $db->quoteName('up.user_id') . ' = ' . $db->quoteName('u.id')
                . ' AND ' . $db->quoteName('up.profile_key') . ' = ' . $db->quote('articlenotice.enabled')
            )
            ->join(
                'LEFT',
                $db->quoteName('#__articlenotice_sent', 's')
                . ' ON ' . $db->quoteName('s.user_id') . ' = ' . $db->quoteName('u.id')
                . ' AND ' . $db->quoteName('s.article_id') . ' = ' . (int) $article->id
            )
            ->where('u.block = 0')
            ->where("u.email <> ''")
            ->where($preferenceCondition)
            ->where($db->quoteName('s.article_id') . ' IS NULL');

        $db->setQuery($usersQuery);
        $users = $db->loadObjectList();

        $mailerFactory = Factory::getContainer()->get(MailerFactoryInterface::class);
        $config = Factory::getApplication()->getConfig();

        // Send mail notification for each user
        $nb_to_send = 0;
        $nb_sent = 0;
        foreach ($users as $recipient) {
            $email = trim((string) ($recipient->email ?? ''));

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            // Never send a message of an article/category the recipient cannot view.
            $viewLevels = Access::getAuthorisedViewLevels((int) $recipient->id);

            if (!in_array((int) $article->access, $viewLevels, true)
                || !in_array((int) $article->category_access, $viewLevels, true)) {
                continue;
            }

            $nb_to_send++;

            try {
                $mailer = $mailerFactory->createMailer();
                $mailer->setSender([$config->get('mailfrom'), $config->get('fromname')]);
                $mailer->addRecipient($email);
                $mailer->setSubject(Text::_('PLG_SYSTEM_ARTICLENOTICE_SUBJECT_NEW_ARTICLE') . $article->title);

                // Add unsubscribe link at the bottom of the body
                $secret = (string) $config->get('secret', '');
                $unsubscribeToken = hash_hmac('sha256', (string) (int) $recipient->id, $secret);
                $unsubscribeUrl = Uri::root() . 'index.php?' . http_build_query([
                    'articlenotice_unsubscribe' => 1,
                    'uid' => (int) $recipient->id,
                    'token' => $unsubscribeToken,
                ]);

                $body .= '<hr style="margin-top:28px;border:0;border-top:1px solid #ddd;">'
                    . '<p style="font-size:12px;color:#666;line-height:1.5;">'
                    . Text::_('PLG_SYSTEM_ARTICLENOTICE_UNSUBSCRIBE_TEXT') . ' <a href="'
                    . htmlspecialchars($unsubscribeUrl, ENT_QUOTES, 'UTF-8') . '">'
                    . Text::_('PLG_SYSTEM_ARTICLENOTICE_UNSUBSCRIBE_LINK') . '</a></p>';
                $body .= '</div>';

                $mailer->isHtml(true);
                $mailer->setBody($body);

                if ($mailer->send() === true) {
                    $nb_sent++;
                    $insert = $db->getQuery(true)
                        ->insert($db->quoteName('#__articlenotice_sent'))
                        ->columns([
                            $db->quoteName('article_id'),
                            $db->quoteName('user_id'),
                            $db->quoteName('sent_at'),
                        ])
                        ->values(
                            (int) $article->id . ', '
                            . (int) $recipient->id . ', '
                            . $db->quote(gmdate('Y-m-d H:i:s'))
                        );

                    // The per-article lock prevents concurrent duplicate sends.
                    $db->setQuery($insert)->execute();
                }
            } catch (\Throwable $exception) {
                Log::add(
                    'Articlenotice: email send failed for user ' . (int) $recipient->id
                    . ' and article ' . (int) $article->id . ': ' . $exception->getMessage(),
                    Log::ERROR,
                    'plg_system_articlenotice'
                );
            }
        }

        Log::add(
            $nb_sent . ' mail notifications sent for '. $nb_to_send
            . ' to send for article ' . (int) $article->id . ' : ' . (string) $article->title,
            Log::INFO,
            'plg_system_articlenotice'
        );
    }
}
