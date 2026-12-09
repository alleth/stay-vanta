import { Navigate } from 'react-router-dom'
import { useAuth } from '../context/AuthContext'
import { canOpen, navItem } from '../nav'
import BrandSplash from './BrandSplash'

// Guards routes that require authentication and, given `module` (a path in
// nav.js), that the person may open that module: same scope and permission as
// its Hub tile. UX only; the server checks every request itself.
export default function ProtectedRoute({ children, module, permission }) {
  const auth = useAuth()

  if (auth.loading) return <BrandSplash />
  if (!auth.user) return <Navigate to="/login" replace />
  // Not theirs to open — back to the Hub, not the landing page.
  if (module && !canOpen(navItem(module), auth)) return <Navigate to="/hub" replace />

  // A page that is no module of its own (My time): one permission, at a property.
  if (permission && (auth.scope !== 'property' || !auth.can(permission))) return <Navigate to="/hub" replace />

  return children
}
