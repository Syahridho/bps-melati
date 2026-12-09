import { SidebarMenuBadge, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem } from '@/types';
import { Link } from '@inertiajs/react';

interface NavMenuItemProps {
    item: NavItem;
    active: boolean;
}

export function NavMenuItem({ item, active }: NavMenuItemProps) {
    return (
        <SidebarMenuItem>
            <SidebarMenuButton asChild isActive={active}>
                {item.external ? (
                    <a href={item.url} target="_blank" rel="noopener noreferrer" aria-current={active ? 'page' : undefined}>
                        {item.icon && <item.icon />}
                        <span>{item.title}</span>
                    </a>
                ) : (
                    <Link href={item.url} aria-current={active ? 'page' : undefined}>
                        {item.icon && <item.icon />}
                        <span>{item.title}</span>
                    </Link>
                )}
            </SidebarMenuButton>
            {item.badge != null && item.badge > 0 && (
                <SidebarMenuBadge className="bg-primary text-white peer-hover/menu-button:text-white peer-data-[active=true]/menu-button:text-white dark:bg-blue-500 dark:text-white">
                    {item.badge > 99 ? '99+' : item.badge}
                </SidebarMenuBadge>
            )}
        </SidebarMenuItem>
    );
}
