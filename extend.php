<?php

use Flarum\Extend;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\User\Search\UserSearcher;
use Flarum\User\User;
use LinkRobins\Support\Access;
use LinkRobins\Support\Api\Controller\SupportChatController;
use LinkRobins\Support\Api\Middleware\SupportChatThrottle;
use LinkRobins\Support\Api\Resource\SupportEventResource;
use LinkRobins\Support\Console\CloseResolvedTicketsCommand;
use LinkRobins\Support\Console\HourlySchedule;
use LinkRobins\Support\Event\ReplyPosted;
use LinkRobins\Support\Event\TicketAssigned;
use LinkRobins\Support\Event\TicketChanged;
use LinkRobins\Support\Event\TicketDecided;
use LinkRobins\Support\Event\TicketStatusChanged;
use LinkRobins\Support\Api\Resource\SupportCategoryResource;
use LinkRobins\Support\Api\Resource\SupportReplyResource;
use LinkRobins\Support\Api\Resource\SupportTicketResource;
use LinkRobins\Support\Notification\NewSupportReplyBlueprint;
use LinkRobins\Support\Notification\NewSupportTicketBlueprint;
use LinkRobins\Support\Notification\TicketAssignedBlueprint;
use LinkRobins\Support\Notification\TicketStatusChangedBlueprint;
use LinkRobins\Support\Search\Filter as Filters;
use LinkRobins\Support\Search\EventSearcher;
use LinkRobins\Support\Search\ReplySearcher;
use LinkRobins\Support\Search\TicketSearcher;
use LinkRobins\Support\Extend as SupportExtend;
use LinkRobins\Support\Listener\NotifyTicketTypeDecision;
use LinkRobins\Support\Listener\NotifyTicketTypeStatusChange;
use LinkRobins\Support\Listener\RecordAssignmentTimeline;
use LinkRobins\Support\Listener\RecordStatusChangeTimeline;
use LinkRobins\Support\SupportCategory;
use LinkRobins\Support\SupportEvent;
use LinkRobins\Support\SupportReply;
use LinkRobins\Support\SupportServiceProvider;
use LinkRobins\Support\SupportTicket;
use LinkRobins\Support\TicketType\AppealTicketType;
use LinkRobins\Support\TicketType\StandardTicketType;
use LinkRobins\Support\TicketType\TicketTypeManager;
use LinkRobins\Support\Throttler\TicketCreationThrottler;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__ . '/js/dist/forum.js')
        // The pages' lazily loaded chunks. Without this they are never
        // published and every support route 404s back to the home page.
        ->jsDirectory(__DIR__ . '/js/dist/forum')
        ->css(__DIR__ . '/less/forum.less')
        ->route('/support',                       'linkrobins-support.index')
        ->route('/support/search',                'linkrobins-support.search')
        ->route('/support/new',                   'linkrobins-support.compose')
        ->route('/support/status/{status}',       'linkrobins-support.filtered')
        ->route('/support/{id}',                  'linkrobins-support.show'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__ . '/js/dist/admin.js')
        ->css(__DIR__ . '/less/admin.less'),

    new Extend\Locales(__DIR__ . '/locale'),

    (new Extend\ApiResource(SupportCategoryResource::class)),
    (new Extend\ApiResource(SupportTicketResource::class)),
    (new Extend\ApiResource(SupportReplyResource::class)),
    (new Extend\ApiResource(SupportEventResource::class)),
    (new Extend\ApiResource(\LinkRobins\Support\Api\Resource\SupportSavedReplyResource::class)),

    (new Extend\Routes('api'))
        ->post('/linkrobins-support-chat-key', 'linkrobins-support.chat-key', \LinkRobins\Support\Api\Controller\ChatKeyController::class)
        ->get('/linkrobins-support-chat-status', 'linkrobins-support.chat-status', \LinkRobins\Support\Api\Controller\ChatStatusController::class)
        ->post('/linkrobins-support-chat', 'linkrobins-support.chat', SupportChatController::class)
        ->get('/linkrobins-support-staff', 'linkrobins-support.staff', \LinkRobins\Support\Api\Controller\ListStaffController::class)
        ->post('/linkrobins-support-tickets/{id}/read', 'linkrobins-support.tickets.read', \LinkRobins\Support\Api\Controller\MarkTicketReadController::class)
        ->get('/linkrobins-support-counts', 'linkrobins-support.counts', \LinkRobins\Support\Api\Controller\TicketCountsController::class)
        ->get('/linkrobins-support-stats', 'linkrobins-support.stats-data', \LinkRobins\Support\Api\Controller\TicketStatsController::class),

    // A per-address budget for the guest-open chat route: each call reads the
    // published wiki articles, and nothing else on this extension is open
    // to guests.
    (new Extend\ThrottleApi())
        ->set('linkrobins-support-chat', SupportChatThrottle::class),

    (new Extend\Policy())
        ->modelPolicy(SupportTicket::class,   Access\SupportTicketPolicy::class)
        ->modelPolicy(SupportReply::class,    Access\SupportReplyPolicy::class)
        ->modelPolicy(SupportCategory::class, Access\SupportCategoryPolicy::class)
        ->globalPolicy(Access\GlobalPolicy::class),

    (new Extend\ServiceProvider())
        ->register(SupportServiceProvider::class),

    (new SupportExtend\TicketType())
        ->add(StandardTicketType::ID, StandardTicketType::class)
        ->add(AppealTicketType::ID, AppealTicketType::class),

    (new Extend\SearchDriver(DatabaseSearchDriver::class))
        ->addSearcher(SupportTicket::class, TicketSearcher::class)
        ->setFulltext(TicketSearcher::class, \LinkRobins\Support\Search\TicketFulltextFilter::class)
        ->addFilter(TicketSearcher::class, Filters\StatusFilter::class)
        ->addFilter(TicketSearcher::class, Filters\CategoryFilter::class)
        ->addFilter(TicketSearcher::class, Filters\CategoryIdFilter::class)
        ->addFilter(TicketSearcher::class, Filters\MineFilter::class)
        ->addFilter(TicketSearcher::class, Filters\AssignedFilter::class)
        ->addFilter(TicketSearcher::class, Filters\PriorityFilter::class)
        ->addFilter(TicketSearcher::class, Filters\TicketTypeFilter::class)
        ->addFilter(TicketSearcher::class, Filters\AuthorFilter::class)
        ->addSearcher(SupportReply::class, ReplySearcher::class)
        ->addFilter(ReplySearcher::class, Filters\TicketIdFilter::class)
        ->addSearcher(SupportEvent::class, EventSearcher::class)
        ->addFilter(EventSearcher::class, Filters\EventTicketIdFilter::class)
        // Enables filter[supportAppealBanned]=1 on the core user list (powers
        // the read-only admin appeal-bans list). Without this the filter was
        // ignored and every user was returned.
        ->addFilter(UserSearcher::class, Filters\AppealBannedFilter::class)
        // Enables filter[supportStaff]=1 on the same list, which is how the
        // admin category editor populates its default-assignee picker.
        ->addFilter(UserSearcher::class, Filters\StaffFilter::class),

    (new Extend\Notification())
        ->type(NewSupportReplyBlueprint::class,  ['alert', 'email'])
        ->type(NewSupportTicketBlueprint::class, ['alert', 'email'])
        // Status changes alert by default but do not email: a ticket can move
        // through several statuses in a day, and an inbox copy of each one is
        // the kind of noise that makes people mute support mail altogether.
        // Anyone who wants the emails can switch them on per-type in their
        // own notification settings.
        ->type(TicketStatusChangedBlueprint::class, ['alert'])
        ->type(TicketAssignedBlueprint::class, ['alert', 'email'])
        // One nudge per wait, so both on by default: a member who does not
        // check the forum still hears that staff are waiting on them.
        ->type(\LinkRobins\Support\Notification\AwaitingReplyReminderBlueprint::class, ['alert', 'email']),

    // Close tickets left Resolved and quiet for the configured number of days.
    // Needs `php flarum schedule:run` in cron, like every scheduled task.
    (new Extend\Console())
        ->command(CloseResolvedTicketsCommand::class)
        ->schedule(CloseResolvedTicketsCommand::class, HourlySchedule::class)
        ->command(\LinkRobins\Support\Console\RemindAwaitingTicketsCommand::class)
        ->schedule(\LinkRobins\Support\Console\RemindAwaitingTicketsCommand::class, HourlySchedule::class),

    // Live updates when flarum/realtime is installed: ticket changes and new
    // replies are pushed to whoever has the ticket in view. Each recipient's
    // copy is generated by calling our own API as them, so the usual
    // visibility rules decide who gets what: an owner only ever receives
    // their own tickets, and never an internal note.
    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-realtime', fn () => [
            (new \Flarum\Realtime\Extend\Realtime())
                ->broadcastModelEvent(
                    TicketChanged::class,
                    fn (TicketChanged $event) => $event->ticket,
                    fn (TicketChanged $event) => $event->actor,
                    'linkrobinsSupportTicket'
                )
                ->broadcastModelEvent(
                    ReplyPosted::class,
                    fn (ReplyPosted $event) => $event->reply,
                    fn (ReplyPosted $event) => $event->actor,
                    'linkrobinsSupportReply'
                )
                ->registerModelEndpoint(SupportTicket::class, 'linkrobins-support-tickets')
                ->registerModelEndpoint(SupportReply::class, 'linkrobins-support-replies'),
        ]),

    (new Extend\View())
        ->namespace('linkrobins-support', __DIR__ . '/views'),

    (new Extend\ApiResource(\Flarum\Api\Resource\UserResource::class))
        ->fields(fn () => [
            \Flarum\Api\Schema\Boolean::make('supportAppealBanned')
                ->property('support_appeal_banned')
                ->writable(function ($model, \Flarum\Api\Context $context) {
                    // Moderators with the permission (and admins, who have all
                    // permissions) can toggle a user's appeal-ban from the
                    // user's profile controls.
                    return $context->getActor()->hasPermission('lr-support.manage_appeal_bans');
                })
                ->visible(function ($model, \Flarum\Api\Context $context) {
                    $actor = $context->getActor();
                    if ($actor->isGuest()) return false;
                    return $actor->hasPermission('lr-support.manage_appeal_bans')
                        || (int) $actor->id === (int) $model->id;
                }),
        ]),

    (new Extend\ApiResource(\Flarum\Api\Resource\ForumResource::class))
        ->fields(fn () => [
            // Whether the current user may toggle appeal-bans (shown as a
            // control in the user's profile dropdown). Admins always pass.
            \Flarum\Api\Schema\Boolean::make('canManageSupportAppealBans')
                ->get(fn ($model, \Flarum\Api\Context $context) =>
                    ! $context->getActor()->isGuest()
                    && $context->getActor()->hasPermission('lr-support.manage_appeal_bans')),

            \Flarum\Api\Schema\Boolean::make('canCreateSupportTicket')
                ->get(function ($model, \Flarum\Api\Context $context) {
                    $actor = $context->getActor();
                    if ($actor->isGuest()) {
                        return false;
                    }
                    // A policy can() shouldn't throw under normal operation;
                    // if it somehow does, degrade to false rather than 500 the
                    // forum boot payload (this field ships on every forum
                    // response). Mirrors the supportAppealBanned/supportSuspended
                    // probes below -- no logger resolve() in the field closure.
                    try {
                        return $actor->can('createTicket');
                    } catch (\Throwable $e) {
                        return false;
                    }
                }),

            \Flarum\Api\Schema\Boolean::make('canHandleSupportTickets')
                ->get(function ($model, \Flarum\Api\Context $context) {
                    $actor = $context->getActor();
                    if ($actor->isGuest()) {
                        return false;
                    }
                    try {
                        return $actor->can('handleTickets');
                    } catch (\Throwable $e) {
                        return false;
                    }
                }),

            \Flarum\Api\Schema\Boolean::make('supportAppealBanned')
                ->get(function ($model, \Flarum\Api\Context $context) {
                    $actor = $context->getActor();
                    if ($actor->isGuest()) {
                        return false;
                    }
                    try {
                        return (bool) $actor->getAttribute('support_appeal_banned');
                    } catch (\Throwable $e) {
                        return false;
                    }
                }),

            \Flarum\Api\Schema\Boolean::make('supportSuspended')
                ->get(function ($model, \Flarum\Api\Context $context) {
                    $actor = $context->getActor();
                    if ($actor->isGuest()) {
                        return false;
                    }
                    try {
                        return \LinkRobins\Support\UserState::isSuspended($actor);
                    } catch (\Throwable $e) {
                        return false;
                    }
                }),

            \Flarum\Api\Schema\Arr::make('supportTicketTypes')
                ->get(function () {
                    try {
                        /** @var TicketTypeManager $manager */
                        $manager = resolve(TicketTypeManager::class);
                        $types = [];
                        foreach ($manager->all() as $id => $driver) {
                            $types[] = [
                                'id' => $id,
                                'name' => $driver->name(),
                                'isAppeal' => $driver->isAppeal(),
                            ];
                        }
                        return $types;
                    } catch (\Throwable) {
                        return [];
                    }
                }),
        ]),

    // Navigation switches. Two of these default ON, which is the case the
    // Serializing listener below exists for: a `false` arrives as '' and an
    // empty stored value would otherwise fall back to the default, so the
    // checkbox would spring back on while the forum treated it as off.
    (new Extend\Event())
        ->listen(\Flarum\Settings\Event\Serializing::class, function (\Flarum\Settings\Event\Serializing $event) {
            if (in_array($event->key, [
                'linkrobins-support.chat_enabled',
                'linkrobins-support.chat_guests',
                'linkrobins-support.chat_disable_wiki',
                'linkrobins-support.chat_us_only',
                'linkrobins-support.chat_sensitive_payments',
                'linkrobins-support.chat_sensitive_security',
                'linkrobins-support.chat_sensitive_account',
                'linkrobins-support.chat_ai',
                'linkrobins-support.nav_in_sidebar',
                'linkrobins-support.nav_in_account_menu',
                'linkrobins-support.forum_nav_on_support_pages',
            ], true)) {
                $event->value = $event->value === '' || $event->value === '0' ? '0' : '1';
            }
        })
        // The admin page is told whether each provider has a key (and where it comes from) and what the chat's
        // AI still lacks, never the stored key itself: the raw values are removed from the payload.
        ->listen(\Flarum\Settings\Event\Deserializing::class, function (\Flarum\Settings\Event\Deserializing $event) {
            foreach (\LinkRobins\Support\Ai\ProviderKeys::PROVIDERS as $provider) {
                unset($event->settings[\LinkRobins\Support\Ai\ProviderKeys::settingName($provider)]);
                $event->settings['linkrobins-support.chat_key_state_' . $provider] = '';
            }
            $event->settings['linkrobins-support.chat_missing'] = '';

            try {
                $status = resolve(\LinkRobins\Support\Ai\ChatStatus::class)->toArray();
                foreach ($status['keyStates'] as $provider => $state) {
                    $event->settings['linkrobins-support.chat_key_state_' . $provider] = $state;
                }
                $event->settings['linkrobins-support.chat_missing'] = implode(',', $status['missing']);
            } catch (\Throwable) {
                // The admin page still loads; it just cannot say what is missing.
            }
        })
        ->listen(TicketStatusChanged::class, RecordStatusChangeTimeline::class)
        ->listen(TicketStatusChanged::class, NotifyTicketTypeStatusChange::class)
        ->listen(TicketAssigned::class, RecordAssignmentTimeline::class)
        ->listen(TicketDecided::class, NotifyTicketTypeDecision::class),

    (new Extend\Settings())
        ->default('linkrobins-support.chat_enabled', '0')
        ->default('linkrobins-support.chat_guests', '0')
        ->default('linkrobins-support.chat_ai', '0')
        ->default('linkrobins-support.chat_provider', 'anthropic')
        ->default('linkrobins-support.chat_ai_budget_usd', '5.00')
        ->default('linkrobins-support.chat_ai_visitor_daily_usd', '0.25')
        ->default('linkrobins-support.chat_effort', '')
        ->default('linkrobins-support.chat_us_only', '0')
        // Each group of sensitive topics is handed to a person unless switched off.
        ->default('linkrobins-support.chat_sensitive_payments', '1')
        ->default('linkrobins-support.chat_sensitive_security', '1')
        ->default('linkrobins-support.chat_sensitive_account', '1')
        ->serializeToForum('supportChatEnabled', 'linkrobins-support.chat_enabled', fn ($v) => (bool) $v)
        ->serializeToForum('supportChatGuests', 'linkrobins-support.chat_guests', fn ($v) => (bool) $v)
        ->serializeToForum('supportChatAi', 'linkrobins-support.chat_ai', fn ($v) => (bool) $v)
        ->default('linkrobins-support.nav_in_sidebar',             '1')
        ->default('linkrobins-support.nav_in_account_menu',        '1')
        ->default('linkrobins-support.forum_nav_on_support_pages', '0')
        // Only an absent value means "never set", so it takes the default.
        // Anything stored is read for what it is: '' and '0' are both off.
        ->serializeToForum('linkrobinsSupportNavInSidebar', 'linkrobins-support.nav_in_sidebar', fn ($value) => $value === null ? true : (bool) $value)
        ->serializeToForum('linkrobinsSupportNavInAccountMenu', 'linkrobins-support.nav_in_account_menu', fn ($value) => $value === null ? true : (bool) $value)
        ->serializeToForum('linkrobinsSupportForumNavOnSupportPages', 'linkrobins-support.forum_nav_on_support_pages', fn ($value) => (bool) $value)
        ->default('linkrobins-support.appeal_limit_per_window',    '3')
        ->default('linkrobins-support.appeal_window_days',         '30')
        ->default('linkrobins-support.appeal_max_concurrent_open', '1')
        ->default('linkrobins-support.general_limit_per_window',   '10')
        ->default('linkrobins-support.general_window_hours',       '24')
        ->default(CloseResolvedTicketsCommand::SETTING,            '7')
        ->default(\LinkRobins\Support\Console\RemindAwaitingTicketsCommand::SETTING, '3'),
        // Note: these settings are consumed server-side by RateLimiter; they
        // are intentionally NOT serialized to the forum frontend (the JS never
        // reads them).

    (new Extend\ThrottleApi())
        ->set('linkrobinsSupportTicketTimeout', TicketCreationThrottler::class),
];
