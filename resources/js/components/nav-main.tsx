import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import type { ComponentProps, HTMLAttributes } from 'react';
import { useState } from 'react';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { cn } from '@/lib/utils';
import type { NavItem } from '@/types';

/**
 * The navigating element for a nav item. Props are forwarded so that a parent using
 * `asChild` (SidebarMenuButton's Slot) can merge its classes and attributes onto it;
 * without that the button's layout classes are lost and the icon stacks above the label.
 */
function ItemLink({
    item,
    ...props
}: { item: NavItem } & HTMLAttributes<HTMLAnchorElement>) {
    return item.external ? (
        <a
            {...props}
            href={item.href as string}
            target="_blank"
            rel="noopener noreferrer"
        >
            {item.icon && <item.icon />}
            <span>{item.title}</span>
        </a>
    ) : (
        <Link
            {...(props as Omit<ComponentProps<typeof Link>, 'href'>)}
            href={item.href}
            prefetch
        >
            {item.icon && <item.icon />}
            <span>{item.title}</span>
        </Link>
    );
}

/**
 * A parent item with children. The whole row toggles the sub list, which starts
 * collapsed; while closed, the row is highlighted if it holds the current page.
 * In icon mode there is no room for the sub list, so the row navigates instead.
 */
function NavSection({ item }: { item: NavItem }) {
    const { isCurrentOrParentUrl, isCurrentUrl } = useCurrentUrl();
    const { state, isMobile } = useSidebar();
    const [open, setOpen] = useState(false);
    const children = item.children ?? [];
    const containsCurrent =
        (!item.external && isCurrentOrParentUrl(item.href)) ||
        children.some((child) => isCurrentOrParentUrl(child.href));

    if (state === 'collapsed' && !isMobile) {
        return (
            <SidebarMenuItem>
                <SidebarMenuButton
                    asChild
                    isActive={containsCurrent}
                    tooltip={{ children: item.title }}
                >
                    <ItemLink item={item} />
                </SidebarMenuButton>
            </SidebarMenuItem>
        );
    }

    return (
        <Collapsible asChild open={open} onOpenChange={setOpen}>
            <SidebarMenuItem>
                <CollapsibleTrigger asChild>
                    <SidebarMenuButton isActive={containsCurrent && !open}>
                        {item.icon && <item.icon />}
                        <span>{item.title}</span>
                        <ChevronRight
                            className={cn(
                                'ml-auto transition-transform',
                                open && 'rotate-90',
                            )}
                        />
                    </SidebarMenuButton>
                </CollapsibleTrigger>
                <CollapsibleContent>
                    <SidebarMenuSub>
                        {children.map((child) => (
                            <SidebarMenuSubItem key={child.title}>
                                <SidebarMenuSubButton
                                    asChild
                                    isActive={isCurrentUrl(child.href)}
                                >
                                    <Link href={child.href} prefetch>
                                        <span>{child.title}</span>
                                    </Link>
                                </SidebarMenuSubButton>
                            </SidebarMenuSubItem>
                        ))}
                    </SidebarMenuSub>
                </CollapsibleContent>
            </SidebarMenuItem>
        </Collapsible>
    );
}

export function NavMain({
    items = [],
    label = 'Platform',
}: {
    items: NavItem[];
    label?: string;
}) {
    const { isCurrentOrParentUrl } = useCurrentUrl();

    return (
        <SidebarGroup className="px-2 py-0">
            <SidebarGroupLabel>{label}</SidebarGroupLabel>
            <SidebarMenu>
                {items.map((item) =>
                    item.children && item.children.length > 0 ? (
                        <NavSection key={item.title} item={item} />
                    ) : (
                        <SidebarMenuItem key={item.title}>
                            <SidebarMenuButton
                                asChild
                                isActive={
                                    !item.external &&
                                    isCurrentOrParentUrl(item.href)
                                }
                                tooltip={{ children: item.title }}
                            >
                                <ItemLink item={item} />
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    ),
                )}
            </SidebarMenu>
        </SidebarGroup>
    );
}
