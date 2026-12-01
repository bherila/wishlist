import { ArrowLeft, ArrowRight, Check, Copy, Sparkles } from 'lucide-react';
import { useState } from 'react';

import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

import { Notice, SheetDialog, textareaClass } from './Sheet';

type AgentClient = 'chatgpt' | 'muse' | 'claude';

const CLIENTS = [
  { id: 'chatgpt', name: 'ChatGPT', detail: 'Connect a Wishlist plugin for your chats and Dot.' },
  { id: 'muse', name: 'Muse AI', detail: 'Create your add-in with one chat message.' },
  { id: 'claude', name: 'Claude', detail: 'Add a connector for your chats and Duet.' },
] as const;

const GUIDES = {
  chatgpt: {
    title: 'Add your Wishlist plugin',
    steps: [
      'In ChatGPT on the web, open Plugins, select +, then Add custom MCP server.',
      'Name it Wishlist, paste the server URL below, and choose OAuth authentication. Review the permissions and create the plugin.',
      'Sign in to Wishlist when prompted, approve the access you want, and install the plugin. In a new chat, type @ and select Wishlist.',
    ],
    note: 'If you have the older Apps screen, use Settings → Apps → Create instead. Custom connections and write actions depend on your plan and workspace permissions; ask your workspace admin if the option is missing.',
    help: 'https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt',
  },
  muse: {
    title: 'One message, a whole new way to gift',
    steps: [
      'Copy the setup message below and paste it into a regular Muse AI chat.',
      'Muse builds a Wishlist add-in connected to the MCP endpoint, then offers an OAuth connection.',
      'Follow the connection prompt, sign in to Wishlist, and approve the access you want. Then keep chatting!',
    ],
    note: 'Start in the regular chat: there is no Muse setting to add this connection.',
    help: null,
  },
  claude: {
    title: 'Give Claude a Wishlist connection',
    steps: [
      'In Claude, open Customize → Connectors, select + Add, then Add custom connector.',
      'Name it Wishlist and paste the server URL below. Continue with OAuth sign-in; if asked how to identify the client, choose Register automatically.',
      'Connect, sign in to Wishlist, and approve the access you want. Enable Wishlist from the + menu in your conversation.',
    ],
    note: 'On a team plan, your organization owner may need to add the connector before you can connect your own account.',
    help: 'https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp',
  },
};

const IDEAS = [
  { title: 'Make room for a little magic', prompt: 'Show my wishlists and the lists shared with me. Help me plan my gift shopping.' },
  { title: 'Build your next celebration', prompt: 'Help me create a birthday wishlist. Ask me for its name and date first.' },
  { title: 'Save a great find', prompt: 'Help me add an item to my wishlist. Ask me which list, the item name, link, price, and quantity.' },
  { title: 'Find the perfect gift', prompt: 'Show unclaimed gifts under $50 on lists shared with me. Ask which gift I want before claiming it.' },
  { title: 'Coordinate the surprise', prompt: 'Help me write a family-only message about a gift on a list shared with me. Ask me which item and what to say before posting.' },
  { title: 'Bring everyone together', prompt: 'Help me invite people to a wishlist I own. Confirm the list and email addresses with me before sending invitations.' },
];

interface AgentSetupDialogProps {
  onClose: () => void;
}

export function AgentSetupDialog({ onClose }: AgentSetupDialogProps) {
  const [step, setStep] = useState(0);
  const [client, setClient] = useState<AgentClient>('chatgpt');
  const [copyStatus, setCopyStatus] = useState<{ text: string; failed: boolean } | null>(null);
  const mcpUrl = `${window.location.origin}/api/v1/mcp`;
  const guide = GUIDES[client];
  const clientName = CLIENTS.find((option) => option.id === client)?.name;
  const setup = client === 'muse'
    ? `Create a Wishlist add-in via OAuth to ${mcpUrl}. Connect to this MCP endpoint and let me sign in to my Wishlist account. I want to chat about my wishlists, create lists, add and organize items, claim gifts on lists shared with me, and coordinate with family. Start by showing my lists. Ask me before making changes or sending invitations, and keep gift claims and family-only messages hidden from list owners.`
    : `Connect Wishlist to ${clientName}\n\n${guide.steps.map((text, i) => `${i + 1}. ${text}`).join('\n')}\n\nMCP server URL: ${mcpUrl}\nAuthentication: OAuth\n\n${guide.note}`;

  async function copy(text: string): Promise<void> {
    try {
      await navigator.clipboard.writeText(text);
      setCopyStatus({ text, failed: false });
    } catch {
      setCopyStatus({ text, failed: true });
    }
  }

  function goToStep(next: number): void {
    setCopyStatus(null);
    setStep(next);
  }

  return (
    <SheetDialog
      open
      onOpenChange={(open) => { if (!open) onClose(); }}
      title='Meet your gifting sidekick'
      description='Your wishlists, now part of the conversation. Connect an AI Agent in a few simple steps.'
      className='flex flex-col overflow-hidden'
    >
      <ol aria-label='Setup progress' className='flex shrink-0 gap-2 text-xs sm:text-sm'>
        {['Choose your AI', 'Connect', 'Try it out'].map((label, i) => (
          <li key={label} aria-current={step === i ? 'step' : undefined} className={cn('flex-1 rounded-lg px-2 py-2 text-center', step === i ? 'bg-info font-semibold text-info-foreground' : 'text-muted-foreground')}>
            {i + 1}. {label}
          </li>
        ))}
      </ol>

      <div key={step} className='min-h-0 space-y-4 overflow-y-auto overscroll-contain'>
        {step === 0 ? (
          <div className='space-y-5'>
            <Notice icon={<Sparkles />}>
              Turn “I saw the perfect gift” into a saved wish. Build a birthday list, find a gift within your budget,
              or claim a surprise for someone you love, all in the chat you already use.
            </Notice>
            <fieldset className='space-y-2'>
              <legend className='mb-3 font-semibold'>Which AI would you like to connect?</legend>
              {CLIENTS.map((option) => (
                <label key={option.id} className={cn('flex min-h-16 cursor-pointer items-center gap-3 rounded-xl border p-3', client === option.id ? 'border-primary bg-info' : 'hover:bg-accent')}>
                  <input type='radio' name='agent-client' value={option.id} checked={client === option.id} onChange={() => setClient(option.id)} className='size-4 accent-primary' />
                  <span>
                    <span className='block font-semibold'>{option.name}</span>
                    <span className='text-sm text-muted-foreground'>{option.detail}</span>
                  </span>
                </label>
              ))}
            </fieldset>
            <p className='text-sm text-muted-foreground'>Connect your own account with OAuth. Your assistant can use only the lists and actions you have permission to access.</p>
          </div>
        ) : null}

        {step === 1 ? (
          <div className='space-y-4'>
            <h3 className='text-lg font-semibold'>{guide.title}</h3>
            <ol className='list-decimal space-y-2 pl-5 text-sm leading-relaxed'>
              {guide.steps.map((text) => <li key={text}>{text}</li>)}
            </ol>
            <p className='text-sm text-muted-foreground'>{guide.note}</p>
            <div className='space-y-2'>
              <label htmlFor='agent-mcp-url' className='text-sm font-semibold'>MCP server URL</label>
              <div className='flex gap-2'>
                <input id='agent-mcp-url' readOnly value={mcpUrl} onFocus={(e) => e.currentTarget.select()} className='min-w-0 flex-1 rounded-lg border bg-background px-3 text-sm' />
                <Button variant='outline' className='h-11' onClick={() => void copy(mcpUrl)} aria-label='Copy server URL'>
                  {copyStatus?.text === mcpUrl && !copyStatus.failed ? <Check aria-hidden='true' /> : <Copy aria-hidden='true' />}
                </Button>
              </div>
            </div>
            <div className='space-y-2'>
              <label htmlFor='agent-setup-text' className='text-sm font-semibold'>{client === 'muse' ? 'Paste this into Muse chat' : 'Your setup instructions'}</label>
              <textarea id='agent-setup-text' readOnly value={setup} rows={5} onFocus={(e) => e.currentTarget.select()} className={cn(textareaClass, 'text-sm md:text-sm')} />
              <Button className='min-h-11 w-full' onClick={() => void copy(setup)}>
                <Copy aria-hidden='true' /> {client === 'muse' ? 'Copy setup message' : 'Copy setup instructions'}
              </Button>
            </div>
            <p className='text-sm text-muted-foreground'>Sign in on the connection screen. No password or API key needs to be pasted into a chat.</p>
            {guide.help ? <a href={guide.help} target='_blank' rel='noreferrer' className='text-sm underline'>Official {clientName} connection guide</a> : null}
          </div>
        ) : null}

        {step === 2 ? (
          <div className='space-y-4'>
            <div>
              <h3 className='text-lg font-semibold'>Let the gift ideas flow</h3>
              <p className='mt-1 text-sm text-muted-foreground'>Once you’ve connected in {clientName}, choose a prompt to copy into your chat.</p>
            </div>
            <div className='grid gap-2 sm:grid-cols-2'>
              {IDEAS.map(({ title, prompt }) => (
                <button key={title} type='button' onClick={() => void copy(prompt)} className='rounded-xl border p-3 text-left hover:bg-accent focus-visible:outline-ring'>
                  <span className='flex items-center justify-between gap-2 text-sm font-semibold'>{title}<Copy className='size-4 shrink-0' aria-hidden='true' /></span>
                  <span className='mt-1 block text-sm text-muted-foreground'>{prompt}</span>
                </button>
              ))}
            </div>
            <p className='text-sm text-muted-foreground'>You can also update prices and quantities, reorder items, release your own claims, follow conversations, and adjust notifications. Actions depend on the access you approve.</p>
            <Notice icon={<Sparkles />}>
              The surprise stays a surprise: list owners cannot see gift claims or family-only messages through the connection, just like on Wishlist.
            </Notice>
          </div>
        ) : null}

        <div aria-live='polite' role='status' className='text-sm'>
          {copyStatus ? (copyStatus.failed ? (
            <div className='space-y-2'>
              <p>Clipboard access is unavailable. Select and copy the text below.</p>
              <textarea aria-label='Text to copy manually' readOnly value={copyStatus.text} rows={4} onFocus={(e) => e.currentTarget.select()} className={cn(textareaClass, 'text-sm md:text-sm')} />
            </div>
          ) : 'Copied! Ready to paste.') : null}
        </div>
      </div>
      <div className='flex shrink-0 justify-between gap-3 border-t pt-4'>
        <Button variant='ghost' className='min-h-11' onClick={() => step === 0 ? onClose() : goToStep(step - 1)}>
          {step > 0 ? <ArrowLeft aria-hidden='true' /> : null}{step === 0 ? 'Cancel' : 'Back'}
        </Button>
        <Button className='min-h-11' onClick={() => step === 2 ? onClose() : goToStep(step + 1)}>
          {step === 0 ? 'Continue' : step === 1 ? 'Try it out' : 'Done'}{step < 2 ? <ArrowRight aria-hidden='true' /> : null}
        </Button>
      </div>
    </SheetDialog>
  );
}
