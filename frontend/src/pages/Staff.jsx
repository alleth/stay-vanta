import { useCallback, useEffect, useState } from 'react'
import {
  Card, Table, Button, Badge, Modal, Form, Alert, Tabs, Tab,
} from '../components/ui'
import { useNavigate, useSearchParams } from 'react-router-dom'
import TeamTime from '../components/time/TeamTime'
import { useAuth } from '../context/AuthContext'
import { useProperty } from '../context/PropertyContext'
import { useSubmit } from '../hooks/useSubmit'
import { P } from '../auth/permissions'
import {
  staffDirectory, createStaff, updateStaff, resetStaffPassword, staffAccessHistory,
} from '../api/staff'
import ReasonModal from '../components/ReasonModal'
import RolePicker from '../components/RolePicker'
import AccessHistory from '../components/AccessHistory'
import SupportSessions from '../components/SupportSessions'
import { SkeletonTable } from '../components/Skeleton'
import { roleLabel } from '../utils/roles'
import { notify } from '../utils/notify'
import { ADMIN_NOTICES } from '../utils/adminNotices'

// A colour hint only: nothing decides anything from it (the server says who may do what).
const ROLE_VARIANT = { admin: 'primary', property_owner: 'primary', receptionist: 'info' }

export default function Staff() {
  const { user, can, scope } = useAuth()
  // A staff member's sign-ins and account history (step 10, Manager).
  const canSeeHistory = can(P.STAFF_ACCESS_HISTORY_VIEW)
  const canSeeTime = can(P.STAFF_TIME_VIEW_ALL)
  const [params, setParams] = useSearchParams()
  // Read-only access (a support session, step 10b) sees the list, not the actions.
  const canManage = can(P.STAFF_ACCOUNT_MANAGE)
  const { propertyId } = useProperty()
  // Who you may act on comes from the server (Phase 3a, by permissions): a
  // role below your own, or your own account. Never a peer or someone above.
  const isSelf = (u) => u.id === user?.id
  const canSetPassword = (u) => canManage && (u.manageable || isSelf(u))
  const [staff, setStaff] = useState([])
  const [assignable, setAssignable] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState(null)
  const [modal, setModal] = useState(null) // 'add' | { type: 'reset', user, self } | { type: 'history', user }
  // The account being switched off or on: it asks why (step 10).
  const [switching, setSwitching] = useState(null)

  // `?new=1` (Operations' quick action) opens Add staff once the roles you may give are in.
  const wantsNew = params.get('new') === '1'
  const canAdd = canManage && assignable.length > 0
  useEffect(() => {
    if (!wantsNew || !canAdd) return
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setModal('add')
    setParams({}, { replace: true })
  }, [wantsNew, canAdd, setParams])

  const refresh = useCallback(async () => {
    if (!propertyId) return
    try {
      const directory = await staffDirectory(propertyId)
      setStaff(directory.users)
      setAssignable(directory.assignable_roles ?? [])
      setError(null)
    } catch {
      setError('Could not load staff.')
    } finally {
      setLoading(false)
    }
  }, [propertyId])

  useEffect(() => {
    // Loads happen after the awaited request resolves; safe data effect.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    refresh()
  }, [refresh])


  if (!propertyId)
    return <Alert variant="info">Select or create a property to manage staff.</Alert>

  return (
    <div>
      <div className="mb-4 flex items-center justify-between">
        <div>
          <h1 className="mb-0 text-2xl font-bold">Staff</h1>
          <small className="text-muted">
            {scope === 'platform'
              ? 'Add staff for the selected property.'
              : `Add ${assignable.map((r) => r.name).join(' or ') || 'staff'} for your property.`}
          </small>
        </div>
        {canManage && assignable.length > 0 && <Button onClick={() => setModal('add')}>Add staff</Button>}
      </div>

      {error && <Alert variant="danger">{error}</Alert>}

      <Tabs activeKey={params.get('tab') === 'time' && canSeeTime ? 'time' : params.get('tab') === 'security' && canSeeHistory ? 'security' : 'people'}
        onSelect={(k) => setParams(k === 'people' ? {} : { tab: k })}>
        <Tab eventKey="people" title="People">
          {loading ? (
            <SkeletonTable rows={5} />
          ) : (
            <Card>
              <Table hover>
                <thead>
                  <tr>
                    <th>Name</th><th>Email</th><th>Role</th><th>Status</th>
                    <th className="text-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {staff.length === 0 && (
                    <tr><td colSpan={5} className="py-6 text-center text-muted">No staff yet.</td></tr>
                  )}
                  {staff.map((u) => (
                    <tr key={u.id} className={u.is_active ? '' : 'text-muted'}>
                      <td className="font-semibold">{u.name}</td>
                      <td>{u.email}</td>
                      <td><Badge bg={ROLE_VARIANT[u.role] ?? 'secondary'}>{u.role_name ?? roleLabel(u.role)}</Badge></td>
                      <td>
                        {u.is_active
                          ? <Badge bg="success">active</Badge>
                          : <Badge bg="secondary">inactive</Badge>}
                      </td>
                      <td className="whitespace-nowrap text-right">
                        {canSeeHistory && (u.manageable || isSelf(u)) && (
                          <Button size="sm" variant="outline-secondary" className="mr-2"
                            onClick={() => setModal({ type: 'history', user: u })}>
                            History
                          </Button>
                        )}
                        {canSetPassword(u) && (
                          <Button size="sm" variant="outline-secondary" className="mr-2"
                            onClick={() => setModal({ type: 'reset', user: u, self: u.id === user?.id })}>
                            {u.id === user?.id ? 'Change password' : 'Reset password'}
                          </Button>
                        )}
                        {canManage && u.manageable && !isSelf(u) && (
                          <Button size="sm" variant={u.is_active ? 'outline-danger' : 'outline-success'}
                            onClick={() => setSwitching(u)}>
                            {u.is_active ? 'Deactivate' : 'Reactivate'}
                          </Button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </Table>
            </Card>
          )}
        </Tab>
        {canSeeTime && (
          <Tab eventKey="time" title="Time">
            <TeamTime propertyId={propertyId} />
          </Tab>
        )}
        {canSeeHistory && (
          <Tab eventKey="security" title="Security">
            <SupportSessions />
          </Tab>
        )}
      </Tabs>

      {modal === 'add' && (
        <AddStaffModal
          roles={assignable}
          propertyId={propertyId}
          onClose={() => setModal(null)}
          onSaved={() => { setModal(null); refresh() }}
        />
      )}
      <ReasonModal show={switching !== null}
        title={switching ? `${switching.is_active ? 'Deactivate' : 'Reactivate'} ${switching.name}` : ''}
        description={switching && (switching.is_active
          ? 'They are signed out at once and can’t sign in until the account is reactivated. Their history is kept.'
          : 'They can sign in again with their password. No earlier session comes back.')}
        confirmLabel={switching?.is_active ? 'Deactivate' : 'Reactivate'}
        onHide={() => setSwitching(null)}
        onConfirm={async (reason) => {
          await updateStaff(switching.id, { is_active: !switching.is_active, reason })
          notify(ADMIN_NOTICES.staffSwitched(switching.name, !switching.is_active))
          setSwitching(null)
          await refresh()
        }} />
      {modal?.type === 'history' && (
        <Modal show onHide={() => setModal(null)} centered>
          <Modal.Header closeButton><Modal.Title>{modal.user.name}</Modal.Title></Modal.Header>
          <Modal.Body className="max-h-[65vh] overflow-y-auto">
            <AccessHistory load={(page) => staffAccessHistory(modal.user.id, page)} />
          </Modal.Body>
          <Modal.Footer>
            <Button variant="secondary" onClick={() => setModal(null)}>Close</Button>
          </Modal.Footer>
        </Modal>
      )}
      {modal?.type === 'reset' && (
        <ResetPasswordModal
          user={modal.user}
          self={modal.self}
          onClose={() => setModal(null)}
          onSaved={() => setModal(null)}
        />
      )}
    </div>
  )
}

function AddStaffModal({ roles, propertyId, onClose, onSaved }) {
  // The roles you may give (Phase 3a): below your own; any for the Platform Owner.
  const [form, setForm] = useState({
    name: '', email: '', password: '', role_id: roles[0]?.id ?? null,
  })
  const set = (k) => (e) => setForm({ ...form, [k]: e.target.value })
  const { run, busy, err } = useSubmit(async () => {
    const user = await createStaff(form, propertyId)
    onSaved()
    return user
  }, { notice: (user) => ADMIN_NOTICES.staffCreated(user?.name) })

  return (
    <Modal show onHide={onClose} centered locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>Add staff</Modal.Title></Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          <RolePicker roles={roles} value={form.role_id} onChange={(id) => setForm({ ...form, role_id: id })} />
          <Form.Group className="mb-4">
            <Form.Label>Name</Form.Label>
            <Form.Control value={form.name} onChange={set('name')} required autoFocus />
          </Form.Group>
          <Form.Group className="mb-4">
            <Form.Label>Email</Form.Label>
            <Form.Control type="email" value={form.email} onChange={set('email')} required />
          </Form.Group>
          <Form.Group>
            <Form.Label>Temporary password</Form.Label>
            <Form.Control type="text" value={form.password} onChange={set('password')}
              minLength={8} required placeholder="min 8 characters" />
            <Form.Text muted>Share this with the staff member; they can sign in immediately.</Form.Text>
          </Form.Group>
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button type="submit" busy={busy} busyText="Saving…">Create account</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}

function ResetPasswordModal({ user, self, onClose, onSaved }) {
  const { logout } = useAuth()
  const navigate = useNavigate()
  const [password, setPassword] = useState('')
  // Your own: prove it's you. Someone else's: say why (step 10).
  const [current, setCurrent] = useState('')
  const [reason, setReason] = useState('')
  const [done, setDone] = useState(false)
  const { run, busy, err } = useSubmit(async () => {
    await resetStaffPassword(user.id, password, self ? { current_password: current } : { reason: reason.trim() })
    setDone(true)
  })
  // Your session ended with the change: sign in again with the new password.
  const finish = () => {
    if (!self) { onSaved(); return }
    logout()
    navigate('/login')
  }

  return (
    <Modal show onHide={done ? finish : onClose} centered locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton>
          <Modal.Title>{self ? 'Change my password' : `Reset password — ${user.name}`}</Modal.Title>
        </Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          {done ? (
            <Alert variant="success" className="mb-0">
              Password updated. {self
                ? 'Sign in again with your new password.'
                : 'They were signed out and sign in with the new password.'}
            </Alert>
          ) : (
            <div className="grid gap-4">
              {self && (
                <Form.Group>
                  <Form.Label>Current password</Form.Label>
                  <Form.Control type="password" value={current} onChange={(e) => setCurrent(e.target.value)}
                    required autoFocus autoComplete="current-password" />
                </Form.Group>
              )}
              <Form.Group>
                <Form.Label>New {self ? '' : 'temporary '}password</Form.Label>
                <Form.Control type="text" value={password} onChange={(e) => setPassword(e.target.value)}
                  minLength={8} required autoFocus={!self} placeholder="min 8 characters" />
              </Form.Group>
              {!self && (
                <Form.Group>
                  <Form.Label>Reason</Form.Label>
                  <Form.Control as="textarea" rows={2} maxLength={500} value={reason}
                    onChange={(e) => setReason(e.target.value)} required minLength={5}
                    placeholder="e.g. Forgot their password" />
                  <Form.Text>Saved in their account history and can’t be edited later.</Form.Text>
                </Form.Group>
              )}
            </div>
          )}
        </Modal.Body>
        <Modal.Footer>
          {done ? (
            <Button onClick={finish}>{self ? 'Sign in again' : 'Done'}</Button>
          ) : (
            <>
              <Button variant="secondary" onClick={onClose} disabled={busy}>Cancel</Button>
              <Button type="submit" busy={busy} busyText="Saving…">Reset</Button>
            </>
          )}
        </Modal.Footer>
      </Form>
    </Modal>
  )
}
