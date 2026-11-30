import { Spinner } from '@/components/ui/spinner';

export function PageLoading() {
  return (
    <div className='flex min-h-48 items-center justify-center text-muted-foreground' role='status' aria-label='Loading'>
      <Spinner />
    </div>
  );
}

interface PageErrorProps {
  message: string;
}

export function PageError({ message }: PageErrorProps) {
  const notFound = /not found/i.test(message);
  return (
    <div className='mx-auto flex max-w-md flex-col items-center gap-3 py-16 text-center'>
      <h1 className='text-2xl font-bold'>{notFound ? "We couldn't find that" : 'Something went wrong'}</h1>
      <p className='m-0'>{notFound ? 'It may have been removed, or you may not have access to it.' : message}</p>
      <a href='/' className='min-h-11 font-semibold'>
        Back to my lists
      </a>
    </div>
  );
}
