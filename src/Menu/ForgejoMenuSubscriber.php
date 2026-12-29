<?php

declare(strict_types=1);

namespace Survos\ForgejoBundle\Menu;

use Survos\MenuBundle\Attribute\AsMenuListener;
use Survos\MenuBundle\Event\MenuEvent;
use Survos\MenuBundle\MenuSlot;
use Survos\TablerBundle\Menu\MenuBuilderTrait;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * "Forgejo" dropdown in the Tabler admin navbar: a link to each configured forge's web interface. No network call;
 * tokens are never part of a link. Shown in debug mode, as the admin bar itself is, and otherwise only to the admin role.
 */
final class ForgejoMenuSubscriber
{
    use MenuBuilderTrait;

    /** @param array<string, array{uri: string, orgs: list<string>}> $forges connection name => web address and the organizations to list */
    public function __construct(
        private readonly array $forges,
        private readonly string $role,
        private readonly ?AuthorizationCheckerInterface $auth = null,
        private readonly bool $debug = false,
    ) {
    }

    #[AsMenuListener(MenuSlot::ADMIN_NAVBAR_MENU)]
    public function onAdminNavbarMenu(MenuEvent $event): void
    {
        if ([] === $this->forges || (!$this->debug && !$this->auth?->isGranted($this->role))) {
            return;
        }
        $menu = $this->addSubmenu($event->getMenu(), 'Forgejo', 'tabler:git-branch', translationDomain: false);
        $first = true;
        foreach ($this->forges as $name => $forge) {
            $uri = rtrim($forge['uri'], '/');
            $this->add($menu, label: ucfirst($name).' · '.(parse_url($uri, PHP_URL_HOST) ?: $uri), uri: $uri.'/', icon: 'tabler:server',
                external: true, dividerBefore: !$first, translationDomain: false);
            foreach ($forge['orgs'] as $org) {
                $this->add($menu, label: $org, uri: $uri.'/'.rawurlencode($org), icon: 'tabler:users', external: true, translationDomain: false);
            }
            $first = false;
        }
    }
}
