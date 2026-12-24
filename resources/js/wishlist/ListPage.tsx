import { useCallback, useEffect, useMemo, useState } from 'react';

import { api } from '@/api/client';
import type { DetailSuggestion, ListDetail, Member, OwnerItem, Person } from '@/api/types';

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
  const [suggestions, setSuggestions] = useState<DetailSuggestion[]>([]);

  const load = useCallback(() => {
    api.getList(listId).then(setList, (e: unknown) => setError(errorText(e)));
  }, [listId]);

  useEffect(load, [load]);

  const isOwner = list?.role === 'owner';
  useEffect(() => {
    if (list?.id !== listId) return undefined;
    let current = true;
    api.listMembers(listId).then((data) => { if (current) setMembers(data); }, () => { if (current) setMembers([]); });
    return () => { current = false; };
  }, [list?.id, listId, inviteOpen]);

  // Details used before, refreshed each time the editor opens so a detail just saved is offered.
  useEffect(() => {
    if (isOwner && editorOpen) api.suggestItemDetails().then(setSuggestions, () => setSuggestions([]));
  }, [isOwner, editorOpen]);

  const claimClient = useMemo(
    () => ({
      recordClaim: api.recordClaim,
      confirmClaim: api.confirmClaim,
      withdrawClaim: api.withdrawClaim,
      claim: api.claim,
      release: api.release,
      setClaimDone: api.setClaimDone,
      setReimbursed: api.setReimbursed,
      addGift: api.addGift,
      updateGift: api.updateGift,
      removeGift: api.removeGift,
      linkGift: api.linkGift,
      dismissMatch: api.dismissMatch,
    }),
    [],
  );
  const alreadyHaveClient = useMemo(() => ({ addAlreadyHave: api.addAlreadyHave, removeAlreadyHave: api.removeAlreadyHave }), []);
  const inviteClient = useMemo<InviteClient>(
    () => ({
      suggest: (q) => api.suggestInvites(listId, q),
      invite: (emails, note) => api.invite(listId, { emails, note }),
      listMembers: () => api.listMembers(listId),
      resend: (m) => api.resendInvite(listId, m.id),
      remove: (m) => api.removeMember(listId, m.id),
      invitation: (m) => api.memberInvitation(listId, m.id),
      links: () => api.listLinks(listId),
      makeLink: (label) => api.makeListLink(listId, label),
      cancelLink: (link) => api.cancelListLink(listId, link.id),
    }),
    [listId],
  );

  if (error) return <PageError message={error} />;
  if (!list) return <PageLoading />;

  if (list.role === 'guest') {
    return <GuestListView guests={members.filter((m) => m.role === 'guest' && m.status === 'joined' && m.user_id != null && String(m.user_id) !== String(me.id))} list={list} me={me} client={claimClient} />;
  }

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
        onInvite={() => setInviteOpen(true)}
        alreadyHaveClient={alreadyHaveClient}
        onAlreadyHaveChange={(entries) => setList((current) => (current?.role === 'owner' ? { ...current, already_have: entries } : current))}
      />
      <ItemEditorDialog
        open={editorOpen}
        onOpenChange={setEditorOpen}
        listTitle={list.title}
        item={editing}
        detailSuggestions={suggestions}
        onSave={async (input) => {
          if (editing) await api.updateItem(editing.id, input);
          else await api.createItem(list.id, input);
          load();
        }}
        onMove={async (item) => {
          await api.moveToAlreadyHave(item.id);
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
