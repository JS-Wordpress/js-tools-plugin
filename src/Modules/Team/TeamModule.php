<?php

declare(strict_types=1);

namespace JSTools\Modules\Team;

use JSTools\Core\Container;
use JSTools\Core\ModuleInterface;

final class TeamModule implements ModuleInterface
{
    public function __construct(private readonly Container $container) { }

    public function id(): string {
        return 'team';
    }

    public function register(Container $container): void {
        /*
         * Später:
         *
         * $container->set(
         *     TeamRepositoryInterface::class,
         *     fn (): TeamRepositoryInterface =>
         *         new WordPressTeamRepository()
         * );
         */
    }

    public function boot(): void {
        add_action(
            'init',
            [$this, 'registerWordPressComponents']
        );
    }

    public function registerWordPressComponents(): void {
        do_action('js_tools/team/loaded');
    }
}