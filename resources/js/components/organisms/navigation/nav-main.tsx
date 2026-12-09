import { NavMenuItem } from '@/components/molecules/nav-menu-item';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
} from '@/components/ui/sidebar';
import { useNavContext } from '@/hooks/use-nav-context';
import { type NavItem } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

// Halaman utama dashboard harus cocok persis, kalau tidak akan menyala di semua halaman turunannya.
const EXACT_MATCH_URLS = ['/dashboard/admin', '/dashboard/operator'];

function getPath(url: string): string {
    return url.split('?')[0].split('#')[0];
}

function isUrlActive(itemUrl: string, currentUrl: string, activeMenuPath: string | null): boolean {
    const itemPath = getPath(itemUrl);

    if (activeMenuPath !== null) {
        return itemPath === activeMenuPath;
    }

    const currentPath = getPath(currentUrl);

    if (EXACT_MATCH_URLS.includes(itemPath)) {
        return currentPath === itemPath;
    }

    return currentPath === itemPath || currentPath.startsWith(itemPath + '/');
}

function isItemActive(item: NavItem, currentUrl: string, activeMenuPath: string | null): boolean {
    const currentPath = getPath(currentUrl);
    const itemPath = getPath(item.url);

    if (activeMenuPath === null && itemPath.startsWith('/settings') && currentPath.startsWith('/settings')) {
        return true;
    }

    if (isUrlActive(item.url, currentUrl, activeMenuPath)) {
        return true;
    }

    return item.items?.some((subItem) => isUrlActive(subItem.url, currentUrl, activeMenuPath)) ?? false;
}

export function NavMain({ items = [] }: { items?: NavItem[] }) {
    const { url } = usePage();
    const navContext = useNavContext();
    const safeItems = Array.isArray(items) ? items : [];

    return (
        <SidebarGroup className="px-2 py-0">
            <SidebarGroupLabel>Menu</SidebarGroupLabel>
            <SidebarMenu>
                {safeItems.map((item) => {
                    const subItems = item.items ?? [];
                    const itemActive = isItemActive(item, url, navContext.activeMenuPath);

                    return subItems.length > 0 ? (
                        <Collapsible key={item.title} asChild defaultOpen={itemActive} className="group/collapsible">
                            <SidebarMenuItem>
                                <CollapsibleTrigger asChild>
                                    <SidebarMenuButton tooltip={item.title}>
                                        {item.icon && <item.icon />}
                                        <span>{item.title}</span>
                                        <ChevronRight className="ml-auto transition-transform duration-200 group-data-[state=open]/collapsible:rotate-90" />
                                    </SidebarMenuButton>
                                </CollapsibleTrigger>
                                <CollapsibleContent>
                                    <SidebarMenuSub>
                                        {subItems.map((subItem) => {
                                            const subActive = isUrlActive(subItem.url, url, navContext.activeMenuPath);
                                            return (
                                                <SidebarMenuSubItem key={subItem.title}>
                                                    <SidebarMenuSubButton asChild isActive={subActive}>
                                                        <Link href={subItem.url} aria-current={subActive ? 'page' : undefined}>
                                                            <span>{subItem.title}</span>
                                                        </Link>
                                                    </SidebarMenuSubButton>
                                                </SidebarMenuSubItem>
                                            );
                                        })}
                                    </SidebarMenuSub>
                                </CollapsibleContent>
                            </SidebarMenuItem>
                        </Collapsible>
                    ) : (
                        <NavMenuItem key={item.title} item={item} active={itemActive} />
                    );
                })}
            </SidebarMenu>
        </SidebarGroup>
    );
}
