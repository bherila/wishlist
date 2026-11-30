import * as React from 'react';

import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';

interface SheetDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  title: string;
  description?: string | undefined;
  children: React.ReactNode;
  className?: string;
}

/**
 * A dialog that is a bottom sheet on phones (full width, anchored to the bottom, clear of
 * the home indicator) and a centred dialog from the `sm` breakpoint up.
 */
export function SheetDialog({ open, onOpenChange, title, description, children, className }: SheetDialogProps) {
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent
        className={cn(
          'bg-card gap-5 rounded-2xl p-6 sm:max-w-xl',
          'max-sm:top-auto max-sm:bottom-0 max-sm:left-0 max-sm:max-h-[92dvh] max-sm:max-w-full max-sm:translate-x-0 max-sm:translate-y-0 max-sm:rounded-b-none max-sm:px-safe max-sm:pb-safe',
          className,
        )}
      >
        <div aria-hidden='true' className='mx-auto -mt-2 h-1.5 w-10 rounded-full bg-border sm:hidden' />
        <DialogHeader className='pr-8 text-left'>
          <DialogTitle className='text-2xl font-bold tracking-tight'>{title}</DialogTitle>
          {description ? <DialogDescription>{description}</DialogDescription> : null}
        </DialogHeader>
        {children}
      </DialogContent>
    </Dialog>
  );
}

interface FieldProps {
  id: string;
  label: string;
  optional?: boolean;
  hint?: string;
  error?: string | null | undefined;
  children: React.ReactNode;
}

export function Field({ id, label, optional, hint, error, children }: FieldProps) {
  return (
    <div className='flex flex-col gap-2'>
      <label htmlFor={id} className='text-[15px] font-semibold text-foreground'>
        {label}
        {optional ? <span className='ml-1 font-normal text-muted-foreground'>(optional)</span> : null}
      </label>
      {children}
      {hint ? <span className='text-[13px] text-muted-foreground'>{hint}</span> : null}
      {error ? (
        <span role='alert' className='text-[13px] text-destructive'>
          {error}
        </span>
      ) : null}
    </div>
  );
}

/** Larger-than-default inputs: 44px targets and 16px text so iOS doesn't zoom. */
export const fieldClass = 'h-11 rounded-lg bg-card text-base md:text-base';
export const textareaClass =
  'w-full rounded-lg border border-input bg-card px-3 py-2.5 text-base shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

interface NoticeProps {
  icon: React.ReactNode;
  children: React.ReactNode;
  className?: string;
}

export function Notice({ icon, children, className }: NoticeProps) {
  return (
    <div className={cn('flex items-start gap-3 rounded-xl bg-info px-4 py-3.5 text-info-foreground', className)}>
      <span className='mt-0.5 flex shrink-0 [&_svg]:size-5' aria-hidden='true'>
        {icon}
      </span>
      <div className='text-sm leading-relaxed [&_p]:text-info-foreground'>{children}</div>
    </div>
  );
}

export function errorText(e: unknown): string {
  if (typeof e === 'string' && e !== '') return e;
  if (e instanceof Error) return e.message;
  return 'Something went wrong. Try again.';
}
