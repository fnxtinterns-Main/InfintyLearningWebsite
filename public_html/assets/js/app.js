document.addEventListener('DOMContentLoaded', function () {

    // ============================================================
    // 1. NAVBAR — scroll state (shrinks + adds shadow)
    // ============================================================
    const navbar = document.querySelector('.navbar');
    if (navbar) {
        let isScrolled = false;
        const updateNav = () => {
            const y = window.scrollY || 0;
            if (!isScrolled && y > 24) {
                isScrolled = true;
                navbar.classList.add('scrolled');
            } else if (isScrolled && y < 8) {
                isScrolled = false;
                navbar.classList.remove('scrolled');
            }
        };
        updateNav();
        window.addEventListener('scroll', updateNav, { passive: true });

        // Prevent navbar from capturing mouse wheel and shifting inner container
        navbar.addEventListener('wheel', function (e) {
            if (e.deltaY !== 0) {
                window.scrollBy({ top: e.deltaY, left: 0, behavior: 'auto' });
                e.preventDefault();
            }
        }, { passive: false });

        // Ensure page is never pushed or stuck in horizontal scroll
        if (window.scrollX !== 0) {
            window.scrollTo({ left: 0, top: window.scrollY });
        }
    }

    // ============================================================
    // 2. MOBILE NAV TOGGLE
    // ============================================================
    const navToggle = document.querySelector('.nav-toggle');
    const navLinks  = document.querySelector('.nav-links');
    if (navToggle && navLinks) {
        navToggle.addEventListener('click', (e) => {
            e.stopPropagation();
            navLinks.classList.toggle('open');
        });

        // Close on click outside
        document.addEventListener('click', (e) => {
            if (!navLinks.contains(e.target) && !navToggle.contains(e.target)) {
                navLinks.classList.remove('open');
            }
        });

        // Close when a link inside mobile nav is clicked
        navLinks.querySelectorAll('a').forEach(link => {
            link.addEventListener('click', () => {
                navLinks.classList.remove('open');
            });
        });
    }

    // ============================================================
    // 3. AUTO-FOCUS OTP INPUT
    // ============================================================
    const otp = document.querySelector('input[name="otp"]');
    if (otp) otp.focus();

    // ============================================================
    // 4. INSTANT FORM FIELD VALIDATION (Real-time blur & input feedback)
    // ============================================================
    function validateField(input, showImmediately) {
        if (!input || input.type === 'hidden' || input.type === 'submit' || input.type === 'button' || input.disabled) {
            return true;
        }

        let errorMsg = '';
        const val = (input.value || '').trim();

        // 1. Password confirmation match
        if (input.name === 'password_confirm' || input.name === 'new_password_confirm') {
            const partnerName = input.name === 'password_confirm' ? 'password' : 'new_password';
            const form = input.closest('form');
            const partner = form ? form.querySelector(`input[name="${partnerName}"]`) : null;
            if (partner && val !== (partner.value || '').trim()) {
                errorMsg = 'Passwords do not match.';
            }
        }

        // 2. Required check
        if (!errorMsg && input.required && val === '') {
            const group = input.closest('.form-group');
            const label = group ? group.querySelector('label') : null;
            const labelText = label ? label.textContent.replace(/[\*\:]/g, '').trim() : '';
            errorMsg = labelText ? `${labelText} is required.` : 'This field is required.';
        }

        // 3. Email validation
        if (!errorMsg && input.type === 'email' && val !== '') {
            const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
            if (!emailRegex.test(val)) {
                errorMsg = 'Please enter a valid email address (e.g. name@example.com).';
            }
        }

        // 4. Phone validation (Indian 10-digit mobile or standard format)
        if (!errorMsg && (input.type === 'tel' || input.name === 'phone' || input.name === 'mobile' || (input.name && input.name.includes('phone'))) && val !== '') {
            const cleaned = val.replace(/[\s\-\(\)]/g, '');
            const phoneRegex = /^(\+91|91|0)?[6-9]\d{9}$/;
            if (!phoneRegex.test(cleaned) && cleaned.length !== 10) {
                errorMsg = 'Please enter a valid 10-digit mobile number.';
            }
        }

        // 5. Min length
        if (!errorMsg && input.minLength && input.minLength > 0 && val.length < input.minLength && val !== '') {
            errorMsg = `Must be at least ${input.minLength} characters.`;
        }

        // 6. Native HTML5 constraint validation
        if (!errorMsg && input.validity && !input.validity.valid) {
            if (input.validity.typeMismatch && input.type === 'url') {
                errorMsg = 'Please enter a valid URL (starting with https://).';
            } else if (input.validity.rangeUnderflow) {
                errorMsg = `Value must be at least ${input.min}.`;
            } else if (input.validity.rangeOverflow) {
                errorMsg = `Value cannot exceed ${input.max}.`;
            } else if (input.validity.patternMismatch) {
                errorMsg = input.title || 'Format is invalid.';
            } else {
                errorMsg = input.validationMessage || 'Invalid input.';
            }
        }

        // UI rendering
        const targetContainer = input.closest('.pw-wrap') || input;
        const parent = targetContainer.parentNode;
        let errEl = parent ? parent.querySelector(`.field-error[data-for="${input.name || input.id}"]`) : null;

        if (errorMsg) {
            if (showImmediately || input.dataset.touched === '1') {
                input.classList.add('is-invalid');
                if (!errEl && parent) {
                    errEl = document.createElement('div');
                    errEl.className = 'field-error';
                    errEl.setAttribute('data-for', input.name || input.id);
                    targetContainer.insertAdjacentElement('afterend', errEl);
                }
                if (errEl) {
                    errEl.innerHTML = `⚠️ <span class="error-msg">${errorMsg}</span>`;
                }
            }
            return false;
        } else {
            input.classList.remove('is-invalid');
            if (errEl) {
                errEl.remove();
            }
            return true;
        }
    }

    // Attach delegated blur, input and change listeners across all forms
    document.addEventListener('blur', function (e) {
        const t = e.target;
        if (t && (t.tagName === 'INPUT' || t.tagName === 'SELECT' || t.tagName === 'TEXTAREA')) {
            t.dataset.touched = '1';
            validateField(t, true);
        }
    }, true);

    document.addEventListener('input', function (e) {
        const t = e.target;
        if (t && (t.tagName === 'INPUT' || t.tagName === 'SELECT' || t.tagName === 'TEXTAREA')) {
            if (t.dataset.touched === '1' || t.classList.contains('is-invalid')) {
                validateField(t, true);
            }
            if (t.name === 'password' || t.name === 'new_password') {
                const form = t.closest('form');
                const confirmField = form ? form.querySelector(`input[name="${t.name}_confirm"]`) : null;
                if (confirmField && confirmField.dataset.touched === '1') {
                    validateField(confirmField, true);
                }
            }
        }
    }, true);

    document.addEventListener('change', function (e) {
        const t = e.target;
        if (t && (t.tagName === 'SELECT' || t.type === 'checkbox' || t.type === 'radio')) {
            t.dataset.touched = '1';
            validateField(t, true);
        }
    }, true);

    // ============================================================
    // 5. AUTO-HIDE ALERTS
    // ============================================================
    document.querySelectorAll('.alert').forEach(a => {
        setTimeout(() => {
            a.style.transition = 'opacity .4s';
            a.style.opacity = '0';
            setTimeout(() => a.remove(), 400);
        }, 6000);
    });

    // ============================================================
    // 6. REVEAL ANIMATIONS ON SCROLL
    // ============================================================
    const io = new IntersectionObserver(entries => {
        entries.forEach(e => {
            if (e.isIntersecting) {
                e.target.classList.add('is-visible');
                io.unobserve(e.target);
            }
        });
    }, { threshold: 0.12, rootMargin: '0px 0px -40px 0px' });

    document.querySelectorAll('.reveal, .reveal-up, .reveal-scale, .reveal-fade').forEach(el => {
        io.observe(el);
    });

    // ============================================================
    // 7. DROPDOWN MENUS
    // ============================================================
    const menus = document.querySelectorAll('.user-menu');

    menus.forEach(menu => {
        const trigger = menu.querySelector('button[aria-haspopup="true"]');
        if (!trigger) return;

        trigger.addEventListener('click', function (e) {
            e.stopPropagation();
            const wasOpen = menu.classList.contains('open');

            menus.forEach(m => {
                m.classList.remove('open');
                const t = m.querySelector('button[aria-haspopup="true"]');
                if (t) t.setAttribute('aria-expanded', 'false');
            });

            if (!wasOpen) {
                menu.classList.add('open');
                trigger.setAttribute('aria-expanded', 'true');
            }
        });
    });

    document.addEventListener('click', function (e) {
        if (!e.target.closest('.user-menu')) {
            menus.forEach(m => {
                m.classList.remove('open');
                const t = m.querySelector('button[aria-haspopup="true"]');
                if (t) t.setAttribute('aria-expanded', 'false');
            });
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            menus.forEach(m => {
                m.classList.remove('open');
                const t = m.querySelector('button[aria-haspopup="true"]');
                if (t) t.setAttribute('aria-expanded', 'false');
            });
        }
    });

    // ============================================================
    // 8. NOTIFICATION CLICK → mark as read & dismiss from panel
    // ============================================================
    document.querySelectorAll('.notif-item').forEach(item => {
        item.addEventListener('click', function (e) {
            const nid = this.dataset.nid;
            const link = this.getAttribute('href');
            if (nid) {
                try {
                    fetch('/notifications-mark-read-handler.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: 'id=' + encodeURIComponent(nid),
                        keepalive: true
                    });
                } catch (err) {}
            }
            // Animate and remove from the list
            this.style.transition = 'all 0.25s ease';
            this.style.opacity = '0';
            this.style.transform = 'translateX(20px)';
            setTimeout(() => {
                const list = item.closest('.notif-list');
                item.remove();
                // Decrement or remove badge
                const badge = document.querySelector('.notif-badge');
                if (badge) {
                    let count = parseInt(badge.textContent.trim(), 10) || 0;
                    count = Math.max(0, count - 1);
                    if (count > 0) {
                        badge.textContent = count;
                    } else {
                        badge.remove();
                    }
                }
                if (list && list.children.length === 0) {
                    const parent = list.parentElement;
                    if (parent && !parent.querySelector('.notif-empty')) {
                        const empty = document.createElement('div');
                        empty.className = 'notif-empty';
                        empty.innerHTML = '<div style="font-size:1.8rem">🔔</div><p class="muted" style="font-size:.85rem">No notifications yet.</p>';
                        parent.appendChild(empty);
                    }
                    const markAllForm = document.querySelector('.notif-mark-all-form');
                    if (markAllForm) markAllForm.remove();
                }
            }, 250);
        });
    });

    // ============================================================
    // 8b. AUTO LOGOUT ON SCREEN LOCK / INACTIVITY (Item 17)
    // ============================================================
    let screenHiddenTime = null;
    document.addEventListener('visibilitychange', function() {
        if (document.visibilityState === 'hidden') {
            screenHiddenTime = Date.now();
        } else if (document.visibilityState === 'visible' && screenHiddenTime) {
            const secondsHidden = (Date.now() - screenHiddenTime) / 1000;
            // Screen locked / off for 15+ minutes -> auto logout
            if (secondsHidden >= 900) {
                window.location.href = '/logout';
            }
            screenHiddenTime = null;
        }
    });

    let idleTimeout;
    function resetIdleTimer() {
        clearTimeout(idleTimeout);
        // 25 minutes of inactivity -> auto logout
        idleTimeout = setTimeout(function() {
            if (document.querySelector('.user-menu')) {
                window.location.href = '/logout';
            }
        }, 1500000);
    }
    ['mousemove', 'keydown', 'touchstart', 'scroll', 'click'].forEach(evt => {
        window.addEventListener(evt, resetIdleTimer, { passive: true });
    });
    resetIdleTimer();

    // ============================================================
    // 9. SHOW / HIDE PASSWORD TOGGLE
    // ============================================================
    (function attachPasswordToggles() {
        const EYE_OPEN = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>';
        const EYE_OFF  = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"></path><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"></path><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>';

        document.querySelectorAll('input[type="password"]').forEach(function (input) {
            if (input.dataset.pwToggled === '1') return;
            input.dataset.pwToggled = '1';

            const wrapper = document.createElement('div');
            wrapper.className = 'pw-wrap';
            input.parentNode.insertBefore(wrapper, input);
            wrapper.appendChild(input);

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'pw-toggle';
            btn.setAttribute('aria-label', 'Show password');
            btn.setAttribute('tabindex', '-1');
            btn.innerHTML = EYE_OPEN;

            btn.addEventListener('click', function (e) {
                e.preventDefault();
                const showing = input.type === 'text';
                if (showing) {
                    input.type = 'password';
                    btn.innerHTML = EYE_OPEN;
                    btn.setAttribute('aria-label', 'Show password');
                    btn.classList.remove('is-on');
                } else {
                    input.type = 'text';
                    btn.innerHTML = EYE_OFF;
                    btn.setAttribute('aria-label', 'Hide password');
                    btn.classList.add('is-on');
                }
                input.focus();
            });

            wrapper.appendChild(btn);
        });
    })();

    // ============================================================
    // 10. FORM SUBMISSION VALIDATION & LOADING STATE
    // ============================================================
    document.querySelectorAll('form').forEach(form => {
        form.addEventListener('submit', function (e) {
            let formIsValid = true;
            let firstInvalidField = null;

            const fields = form.querySelectorAll('input, select, textarea');
            fields.forEach(field => {
                field.dataset.touched = '1';
                const valid = validateField(field, true);
                if (!valid && formIsValid) {
                    formIsValid = false;
                    firstInvalidField = field;
                }
            });

            if (!formIsValid) {
                e.preventDefault();
                e.stopImmediatePropagation();
                if (firstInvalidField) {
                    firstInvalidField.focus();
                    firstInvalidField.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                const submit = form.querySelector('button[type="submit"]');
                if (submit) {
                    submit.classList.remove('is-loading');
                }
                return false;
            }

            const submit = form.querySelector('button[type="submit"]:not([data-no-loading])');
            if (submit && !submit.disabled) {
                submit.classList.add('is-loading');
                setTimeout(() => submit.classList.remove('is-loading'), 15000);
            }
        });
    });

    // ============================================================
    // 11. IMAGE ERROR FALLBACK
    // ============================================================
    document.querySelectorAll('img').forEach(img => {
        img.addEventListener('error', function () {
            this.style.background = 'var(--il-grad-soft)';
            this.style.minHeight = '60px';
            this.alt = this.alt || 'Image unavailable';
        }, { once: true });
    });

    // ============================================================
    // 12. HOMEPAGE — ROTATING WORD
    // ============================================================
    const rotating = document.querySelector('.rotating-word');
    if (rotating) {
        let words = [];
        try {
            words = JSON.parse(rotating.dataset.words || '[]');
        } catch (e) {
            words = ['student', 'learner', 'achiever', 'winner'];
        }
        if (!Array.isArray(words) || !words.length) {
            words = ['student', 'learner', 'achiever', 'winner'];
        }

        let idx = 0;
        rotating.textContent = words[0];

        setInterval(() => {
            rotating.classList.add('is-swapping');
            setTimeout(() => {
                idx = (idx + 1) % words.length;
                rotating.textContent = words[idx];
                rotating.classList.remove('is-swapping');
            }, 400);
        }, 2400);
    }

    // ============================================================
    // 13. HOMEPAGE — COUNTERS (stat band)
    // ============================================================
    const counters = document.querySelectorAll('[data-count]');
    if (counters.length) {
        const animateCounter = (el) => {
            const target = parseInt(el.dataset.count, 10) || 0;
            const duration = 1400;
            const start = performance.now();

            const step = (now) => {
                const progress = Math.min((now - start) / duration, 1);
                const eased = 1 - Math.pow(1 - progress, 3);
                const value = Math.floor(eased * target);
                el.textContent = value.toLocaleString();
                if (progress < 1) {
                    requestAnimationFrame(step);
                } else {
                    el.textContent = target.toLocaleString();
                }
            };
            requestAnimationFrame(step);
        };

        const counterObserver = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting && !entry.target.dataset.counted) {
                    entry.target.dataset.counted = '1';
                    animateCounter(entry.target);
                }
            });
        }, { threshold: 0.4 });

        counters.forEach((el) => counterObserver.observe(el));
    }

    // ============================================================
    // 14. HOMEPAGE — PARTNER TICKER (hide if empty)
    // ============================================================
    const ticker = document.querySelector('.partner-track');
    if (ticker && ticker.children.length < 2) {
        const section = ticker.closest('.partner-section');
        if (section) section.style.display = 'none';
    }

});