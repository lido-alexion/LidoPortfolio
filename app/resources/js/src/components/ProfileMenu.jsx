import React, { useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { userDisplayName } from '../utils/userDisplay';
import ProfileAvatar from './ProfileAvatar';
import ThemeToggle from './ThemeToggle';
import { appUrl } from '../appBase';

const LOGOUT_FAILURE_MESSAGE = 'Logout could not be confirmed. Your session may still be active. Please retry.';

export default function ProfileMenu({ user }) {
    const { logout } = useAuth();
    const [isOpen, setIsOpen] = useState(false);
    const [logoutPending, setLogoutPending] = useState(false);
    const [logoutFailed, setLogoutFailed] = useState(false);
    const logoutInFlight = useRef(false);

    const displayName = userDisplayName(user);
    const hasName = Boolean(user?.name?.trim());
    const activeAccountLabel = user?.is_admin ? 'Administrator account' : 'Investor account';
    const otherAccountLabel = user?.is_admin ? 'Investor' : 'Administrator';
    const otherAccountContext = user?.is_admin ? 'investor' : 'admin';

    const handleLogout = async () => {
        if (logoutInFlight.current) return;
        logoutInFlight.current = true;
        setLogoutPending(true);
        setLogoutFailed(false);
        try {
            await logout();
            setIsOpen(false);
            window.location.href = '/';
        } catch {
            setLogoutFailed(true);
        } finally {
            logoutInFlight.current = false;
            setLogoutPending(false);
        }
    };

    return (
        <div className="dropdown" style={{ position: 'relative', zIndex: 2000 }}>
            <button
                type="button"
                className="lido-profile-toggle dropdown-toggle"
                onClick={(e) => {
                    e.stopPropagation();
                    setIsOpen(!isOpen);
                }}
                aria-expanded={isOpen}
                aria-haspopup="true"
                aria-label={`Profile menu for ${displayName}, ${activeAccountLabel}`}
                title={activeAccountLabel}
            >
                <ProfileAvatar user={user} size={28} />
                <span className="lido-profile-name">{displayName}</span>
                <span className="lido-profile-context">{user?.is_admin ? 'Admin' : 'Investor'}</span>
            </button>

            {isOpen && (
                <>
                    <div
                        style={{
                            position: 'fixed',
                            top: 0,
                            left: 0,
                            right: 0,
                            bottom: 0,
                            zIndex: 1999,
                        }}
                        onClick={() => setIsOpen(false)}
                        aria-hidden="true"
                    />
                    <div
                        className="dropdown-menu lido-profile-menu show border shadow-lg py-2 rounded-3"
                        style={{
                            display: 'block',
                            position: 'absolute',
                            right: 0,
                            top: '100%',
                            marginTop: 8,
                            zIndex: 2000,
                            minWidth: 220,
                        }}
                    >
                        <div className="d-flex align-items-center mb-2 border-bottom lido-profile-menu-header">
                            <div className="ms-3">
                                <ProfileAvatar user={user} size={40} menu />
                            </div>
                            <div className="px-3 py-2">
                                <div className="small text-muted" data-testid="active-account-context">
                                    {activeAccountLabel}
                                </div>
                                <Link
                                    to="/profile"
                                    className="small fw-bold mb-0 d-block text-decoration-none lido-profile-account-link"
                                    onClick={() => setIsOpen(false)}
                                >
                                    {displayName}
                                </Link>
                                {hasName && (
                                    <div className="small mb-0 lido-profile-account-email">{user.email}</div>
                                )}
                            </div>
                        </div>
                        <a
                            href={appUrl(`/?auth_context=${otherAccountContext}`)}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="dropdown-item py-2 small d-flex align-items-center"
                            aria-label={`Open ${otherAccountLabel} account in a new tab`}
                            onClick={() => setIsOpen(false)}
                        >
                            <span className="me-2" aria-hidden="true">↗</span>
                            Open {otherAccountLabel} account in new tab
                        </a>
                        <hr className="dropdown-divider border-secondary my-1 opacity-25" />
                        <ThemeToggle />
                        <Link
                            to="/portfolios"
                            className="dropdown-item py-2 small d-flex align-items-center"
                            onClick={() => setIsOpen(false)}
                        >
                            <span className="me-2">📁</span>
                            Portfolios
                        </Link>
                        <Link
                            to="/settings/portfolio"
                            className="dropdown-item py-2 small d-flex align-items-center"
                            onClick={() => setIsOpen(false)}
                        >
                            <span className="me-2">⚙️</span>
                            Settings
                        </Link>
                        <hr className="dropdown-divider border-secondary my-1 opacity-25" />
                        {logoutFailed && (
                            <div className="alert alert-danger mx-2 my-2 py-2" role="alert">
                                {LOGOUT_FAILURE_MESSAGE}
                            </div>
                        )}
                        <button
                            type="button"
                            className="dropdown-item text-danger py-2 small d-flex align-items-center lido-profile-menu-action"
                            onClick={handleLogout}
                            disabled={logoutPending}
                        >
                            <span className="me-2">🚪</span>
                            {logoutPending ? 'Logging out…' : logoutFailed ? 'Retry logout' : 'Logout'}
                        </button>
                    </div>
                </>
            )}
        </div>
    );
}
