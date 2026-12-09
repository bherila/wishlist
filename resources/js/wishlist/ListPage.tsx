import { useCallback, useEffect, useMemo, useState } from 'react';

import { api } from '@/api/client';
import type { ListDetail, Member, OwnerItem, Person } from '@/api/types';

import { GuestListView } from './GuestListView';
import { type InviteClient, InviteDialog } from './InviteDialog';
import { ItemEditorDialog } from './ItemEditorDialog';
import { OwnerListView } from './OwnerListView';
import { PageError, PageLoading } from './PageState';
import { errorText } from './Sheet';

interface ListPageProps {
  listId: string;
  me: Pick<Person, 'id' | 'name'>;
}

export function ListPage({ listId, me }: ListPageProps) {
  const [list, setList] = useState<ListDetail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [members, setMembers] = useState<Member[]>([]);
  const [editing, setEditing] = useState<OwnerItem | null>(null);
  const [editorOpen, setEditorOpen] = useState(false);
  const [inviteOpen, setInviteOpen] = useState(false);

  const load = useCallback(() => {
    api.getList(listId).then(setList, (e: unknown) => setError(errorText(e)));
  }, [listId]);

  useEffect(load, [load]);

  const isOwner = list?.role === 'owner';
  useEffect(() => {
    if (isOwner) api.listMembers(listId).then(setMembers, () => setMembers([]));
  }, [isOwner, listId, inviteOpen]);

  const claimClient = useMemo(
    () => ({ claim: api.claim, release: api.release, setClaimDone: api.setClaimDone, addGift: api.addGift, removeGift: api.removeGift, linkGift: api.linkGift, dismissMatch: api.dismissMatch }),
    [],
  );
  const inviteClient = useMemo<InviteClient>(
    () => ({
      suggest: (q) => api.suggestInvites(listId, q),
      invite: (emails, note) => api.invite(listId, { emails, note }),
      listMembers: () => api.listMembers(listId),
      resend: (m) => api.resendInvite(listId, m.id),
      remove: (m) => api.removeMember(listId, m.id),
      invitation: (m) => api.memberInvitation(listId, m.id),
    }),
    [listId],
  );

  if (error) return <PageError message={error} />;
  if (!list) return <PageLoading />;

  if (list.role === 'guest') {
    return <GuestListView list={list} me={me} client={claimClient} />;
  }

  const removeItem = async (item: OwnerItem) => {
    if (!window.confirm(`Remove “${item.name}” from your list?`)) return;
    await api.deleteItem(item.id);
    load();
  };

  return (
    <>
      <OwnerListView
        list={list}
        memberNames={members.filter((m) => m.role !== 'owner').map((m) => m.name ?? m.email)}
        onAddItem={() => {
          setEditing(null);
          setEditorOpen(true);
        }}
        onEditItem={(item) => {
          setEditing(item);
          setEditorOpen(true);
        }}
        onRemoveItem={(item) => void removeItem(item).catch((e: unknown) => setError(errorText(e)))}
        onInvite={() => setInviteOpen(true)}
      />
      <ItemEditorDialog
        open={editorOpen}
        onOpenChange={setEditorOpen}
        listTitle={list.title}
        item={editing}
        onSave={async (input) => {
          if (editing) await api.updateItem(editing.id, input);
          else await api.createItem(list.id, input);
          load();
        }}
        onRemove={async (item) => {
          await api.deleteItem(item.id);
          load();
        }}
      />
      <InviteDialog open={inviteOpen} onOpenChange={setInviteOpen} listTitle={list.title} client={inviteClient} />
    </>
  );
}
