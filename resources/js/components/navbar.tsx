import { Bell, Bot, Gift, Laptop, LayoutGrid, LogOut, Moon, Plus, Settings, Sun } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import type { SwitcherApp } from '@/api/types';
import { Button } from '@/components/ui/button';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuGroupLabel,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';
import { AgentSetupDialog } from '@/wishlist/AgentSetupDialog';
import { initials } from '@/wishlist/format';
import { InstallPromptSlot } from '@/wishlist/InstallPromptSlot';

import { ToolboxLink } from './ToolboxLink';

interface NavbarProps {
  authenticated: boolean;
  /** The sign-in page, or null when this application has no identity provider client yet. */
  signInUrl: string | null;
  signOutUrl: string;
  csrfToken: string;
  userName?: string | null;
  /** Family apps from the provider's application registry; the switcher hides when empty. */
  apps?: SwitcherApp[];
  /** The notification settings page. */
  notificationsUrl?: string;
  /** The admin settings page, for a provider administrator; null hides the link. */
  adminSettingsUrl?: string | null;
  currentPath?: string;
}

export type ThemeMode = 'system' | 'dark' | 'light';

function readTheme(): ThemeMode {
  try {
    const saved = localStorage.getItem('theme');
    return saved === 'dark' || saved === 'light' ? saved : 'system';
  } catch {
    return 'system';
  }
}

export function applyTheme(mode: ThemeMode) {
  const prefersDark = window.matchMedia?.('(prefers-color-scheme: dark)').matches ?? false;
  document.documentElement.classList.toggle('dark', mode === 'dark' || (mode === 'system' && prefersDark));
}

function useTheme() {
  const [theme, setTheme] = useState<ThemeMode>(readTheme);
  useEffect(() => {
    applyTheme(theme);
    try {
      localStorage.setItem('theme', theme);
    } catch {
      /* storage unavailable */
    }
  }, [theme]);
  useEffect(() => {
    const mq = window.matchMedia?.('(prefers-color-scheme: dark)');
    if (!mq) return undefined;
    const onChange = () => {
      if (readTheme() === 'system') applyTheme('system');
    };
    mq.addEventListener('change', onChange);
    return () => mq.removeEventListener('change', onChange);
  }, []);
  return [theme, setTheme] as const;
}

const THEMES = [
  { value: 'light', label: 'Light', Icon: Sun },
  { value: 'dark', label: 'Dark', Icon: Moon },
  { value: 'system', label: 'System', Icon: Laptop },
] as const;

interface ThemeToggleProps {
  theme: ThemeMode;
  onChange: (mode: ThemeMode) => void;
}

/** Inline light / dark / system toggle, for signed-out pages. */
export function ThemeToggle({ theme, onChange }: ThemeToggleProps) {
  return (
    <div role='radiogroup' aria-label='Theme' className='inline-flex overflow-hidden rounded-lg border'>
      {THEMES.map(({ value, label, Icon }) => (
        <button
          key={value}
          type='button'
          role='radio'
          aria-checked={theme === value}
          title={label}
          aria-label={label}
          onClick={() => onChange(value)}
          className={cn(
            'flex size-11 items-center justify-center sm:size-9',
            theme === value ? 'bg-inverse text-inverse-foreground' : 'text-muted-foreground hover:bg-accent',
          )}
        >
          <Icon className='size-4' aria-hidden='true' />
        </button>
      ))}
    </div>
  );
}

export default function Navbar({
  authenticated,
  signInUrl,
  signOutUrl,
  csrfToken,
  userName = null,
  apps = [],
  notificationsUrl = '/settings/notifications',
  adminSettingsUrl = null,
  currentPath = typeof window !== 'undefined' ? window.location.pathname : '/',
}: NavbarProps) {
  const [theme, setTheme] = useTheme();
  const [agentSetupOpen, setAgentSetupOpen] = useState(false);
  const signOutForm = useRef<HTMLFormElement | null>(null);

  return (
    <nav className='mx-auto flex h-full max-w-[70rem] items-center gap-2 px-safe sm:gap-4 sm:px-6'>
      <div className='flex shrink-0 flex-col items-start leading-tight'>
        <a href='/' className='flex items-center gap-2 text-foreground no-underline select-none hover:no-underline'>
          <Gift className='size-5.5 text-primary' aria-hidden='true' />
          <span className='text-lg font-bold tracking-tight'>Wishlist</span>
        </a>
        <ToolboxLink />
      </div>

      <ul className='m-0 hidden flex-1 list-none items-center gap-1 p-0 sm:flex'>
        {authenticated ? (
          <li>
            <a
              href='/'
              aria-current={currentPath === '/' ? 'page' : undefined}
              className={cn(
                'rounded-lg px-3 py-2 text-[15px] font-semibold no-underline hover:no-underline',
                currentPath === '/' ? 'bg-info text-info-foreground' : 'text-foreground hover:bg-accent',
              )}
            >
              My lists
            </a>
          </li>
        ) : null}
      </ul>
      <span className='flex-1 sm:hidden' />

      {authenticated ? (
        <>
          <Button asChild className='h-11 px-3 font-semibold sm:px-4'>
            <a href='/?new=1' className='text-primary-foreground no-underline hover:no-underline'>
              <Plus aria-hidden='true' />
              <span className='max-[380px]:sr-only'>New list</span>
            </a>
          </Button>

          {apps.length > 0 ? (
            <DropdownMenu>
              <DropdownMenuTrigger asChild>
                <Button variant='ghost' size='icon' className='size-11' aria-label='Switch app'>
                  <LayoutGrid className='size-5' />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align='end' className='min-w-60'>
                <DropdownMenuGroup>
                  <DropdownMenuGroupLabel>Family apps</DropdownMenuGroupLabel>
                  {apps.map((app) => (
                    <DropdownMenuItem key={app.url} asChild>
                      <a href={app.url} className='flex min-h-11 flex-col items-start gap-0 text-foreground no-underline hover:no-underline'>
                        <span className='font-medium'>
                          {app.name}
                          {app.current ? <span className='ml-1.5 text-xs text-muted-foreground'>(this app)</span> : null}
                        </span>
                        {app.description ? <span className='text-xs text-muted-foreground'>{app.description}</span> : null}
                      </a>
                    </DropdownMenuItem>
                  ))}
                </DropdownMenuGroup>
              </DropdownMenuContent>
            </DropdownMenu>
          ) : null}

          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <button
                type='button'
                aria-label={`Account menu${userName ? ` for ${userName}` : ''}`}
                className='flex size-11 shrink-0 items-center justify-center rounded-full bg-info text-[15px] font-semibold text-info-foreground'
              >
                {initials(userName)}
              </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align='end' className='min-w-60'>
              {userName ? <DropdownMenuLabel>{userName}</DropdownMenuLabel> : null}
              <DropdownMenuGroup>
                <DropdownMenuItem className='min-h-11' onClick={() => setAgentSetupOpen(true)}>
                  <Bot aria-hidden='true' />
                  AI Agent
                </DropdownMenuItem>
                <DropdownMenuItem asChild>
                  <a href={notificationsUrl} className='min-h-11 text-foreground no-underline hover:no-underline'>
                    <Bell aria-hidden='true' />
                    Notifications
                  </a>
                </DropdownMenuItem>
                {adminSettingsUrl ? (
                  <DropdownMenuItem asChild>
                    <a href={adminSettingsUrl} className='min-h-11 text-foreground no-underline hover:no-underline'>
                      <Settings aria-hidden='true' />
                      Admin settings
                    </a>
                  </DropdownMenuItem>
                ) : null}
                <InstallPromptSlot variant='menu' />
              </DropdownMenuGroup>
              <DropdownMenuSeparator />
              <DropdownMenuRadioGroup value={theme} onValueChange={(v: unknown) => setTheme(v as ThemeMode)}>
                <DropdownMenuGroupLabel className='text-xs font-normal text-muted-foreground'>Appearance</DropdownMenuGroupLabel>
                {THEMES.map(({ value, label, Icon }) => (
                  <DropdownMenuRadioItem key={value} value={value} className='min-h-11'>
                    <Icon aria-hidden='true' />
                    {label}
                  </DropdownMenuRadioItem>
                ))}
              </DropdownMenuRadioGroup>
              <DropdownMenuSeparator />
              <DropdownMenuItem className='min-h-11' onClick={() => signOutForm.current?.requestSubmit()}>
                <LogOut aria-hidden='true' />
                Sign out
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
          {agentSetupOpen ? <AgentSetupDialog onClose={() => setAgentSetupOpen(false)} /> : null}
          <form ref={signOutForm} method='post' action={signOutUrl} className='hidden'>
            <input type='hidden' name='_token' value={csrfToken} />
          </form>
        </>
      ) : (
        <>
          <ThemeToggle theme={theme} onChange={setTheme} />
          {signInUrl !== null ? (
            <Button asChild variant='outline' className='h-11'>
              <a href={signInUrl} className='text-foreground no-underline hover:no-underline'>
                Sign in
              </a>
            </Button>
          ) : null}
        </>
      )}
    </nav>
  );
}
