#!/usr/bin/env python3
"""adds a counter for call handles to a private copy of sofia-sip (test only)"""
import sys, re
root = sys.argv[1] + '/libsofia-sip-ua/nua/'
p = root + 'nua_stack.c'; s = open(p, encoding='latin-1').read()
inc = r'''
/* ---- leak test only ---- */
#include <unistd.h>
#include <time.h>
extern long lk_created, lk_freed; void lk_flush(void);
static void lk_report(nua_t *nua)
{
  static char const *dir = (char const *)-1;
  char fn[300], fo[300]; FILE *f; nua_handle_t *nh; long n = 0; char const *port = "5060"; sip_contact_t const *m;
  if (dir == (char const *)-1) dir = getenv("LEAK_DIR");
  if (!dir || !nua->nua_nta) return;
  m = nta_agent_contact(nua->nua_nta);
  if (m && m->m_url->url_port) port = m->m_url->url_port;
  for (nh = nua->nua_handles; nh; nh = nh->nh_next) n++;
  snprintf(fn, sizeof fn, "%s/count.%s", dir, port);
  if ((f = fopen(fn, "a"))) { fprintf(f, "%ld %ld %ld %ld\n", (long)time(NULL), n, __sync_fetch_and_add(&lk_created, 0), __sync_fetch_and_add(&lk_freed, 0)); fclose(f); }
  snprintf(fn, sizeof fn, "%s/dump.%s", dir, port);
  if (access(fn, F_OK) == 0) {
    lk_flush();
    snprintf(fo, sizeof fo, "%s/list.%s.tmp", dir, port);
    if ((f = fopen(fo, "w"))) {
      for (nh = nua->nua_handles; nh; nh = nh->nh_next) {
        nua_dialog_state_t *ds = nh->nh_ds;
        fprintf(f, "%p valid=%d magic=%d destroyed=%d user=%d stack=%d usage=%d cr=%d sr=%d ref=%zu local=%s remote=%s\n", (void *)nh, nh->nh_valid != NULL, nh->nh_magic != NULL,
          nh->nh_destroyed, nh->nh_ref_by_user, nh->nh_ref_by_stack, ds->ds_usage != NULL, ds->ds_cr != NULL, ds->ds_sr != NULL, su_home_refcount(nh->nh_home),
          ds->ds_local && ds->ds_local->a_url->url_user ? ds->ds_local->a_url->url_user : "-", ds->ds_remote && ds->ds_remote->a_url->url_user ? ds->ds_remote->a_url->url_user : "-");
      }
      fclose(f); snprintf(fn, sizeof fn, "%s/list.%s", dir, port); rename(fo, fn);
      snprintf(fn, sizeof fn, "%s/dump.%s", dir, port); unlink(fn);
    }
  }
}
/* ---- end leak test ---- */

'''
mark = "/**@internal\n * Timer routine."
assert s.count(mark) == 1, s.count(mark)
s = s.replace(mark, inc + mark)
a = "  su_timer_set(t, nua_stack_timer, a);\n\n  if (nua->nua_shutdown) {"
assert s.count(a) == 1
s = s.replace(a, "  su_timer_set(t, nua_stack_timer, a);\n  lk_report(nua);\n\n  if (nua->nua_shutdown) {")
open(p, 'w', encoding='latin-1').write(s)

p = root + 'nua_common.c'; s = open(p, encoding='latin-1').read()
a = "static void nh_destructor(void *arg);\n"
assert s.count(a) == 1
s = s.replace(a, a + "\nlong lk_created, lk_freed; /* leak test only */\n#include <time.h>\nstatic FILE *lk_f; void lk_log(char const *what, void *p, void *ra) { struct timespec t; if (!lk_f) { char fn[300]; char const *d = getenv(\"LEAK_DIR\"); if (!d) return; snprintf(fn, sizeof fn, \"%s/handles.log\", d); lk_f = fopen(fn, \"a\"); if (!lk_f) return; } clock_gettime(CLOCK_MONOTONIC, &t); fprintf(lk_f, \"%s %p %ld %p\\n\", what, p, (long)(t.tv_sec * 1000000L + t.tv_nsec / 1000), ra); }\nvoid lk_flush(void) { if (lk_f) fflush(lk_f); }\nstatic void lk_destructor(void *arg) { __sync_fetch_and_add(&lk_freed, 1); lk_log(\"-\", arg, 0); }\n")
a = "    if (nh && _handle_lifetime) {"
assert s.count(a) == 1
s = s.replace(a, "    if (nh) { __sync_fetch_and_add(&lk_created, 1); lk_log(\"+\", nh, 0); su_home_destructor(nh->nh_home, lk_destructor); }\n    if (0 && nh && _handle_lifetime) {")
open(p, 'w', encoding='latin-1').write(s)
p = root + 'nua.c'; s = open(p, encoding='latin-1').read()
a = "  if (NH_IS_VALID(nh) && !NH_IS_DEFAULT(nh)) {\n    nh->nh_valid = NULL;	/* Events are no more delivered to appl. */\n"
assert s.count(a) == 1
s = s.replace(a, "  if (NH_IS_VALID(nh) && !NH_IS_DEFAULT(nh)) {\n    { static int dd = -1; if (dd < 0) { char const *e = getenv(\"LEAK_DD\"); dd = e ? atoi(e) : 0; } if (dd > 0) { struct timespec ts = { 0, (random() % dd) * 1000L }; nanosleep(&ts, NULL); } } /* leak test only: widen the gap between check and change */\n    nh->nh_valid = NULL;	/* Events are no more delivered to appl. */\n")
s = s.replace('#include <stddef.h>\n', '#include <stddef.h>\n#include <stdlib.h>\n#include <time.h>\n', 1)
open(p, 'w', encoding='latin-1').write(s)
print('sofia-sip instrumented')
