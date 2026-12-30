#!/usr/bin/env python3
"""adds an event trace (memory ring, written by the API command lkdump) to a private copy of mod_sofia (test only)"""
import sys
root = sys.argv[1] + '/src/mod/endpoints/mod_sofia/'
rd = lambda f: open(root + f, encoding='utf-8', errors='surrogateescape').read()
def wr(f, s): open(root + f, 'w', encoding='utf-8', errors='surrogateescape').write(s)
def rep(s, a, b, n=1):
    assert s.count(a) == n, (a[:80], s.count(a)); return s.replace(a, b)

h = rd('mod_sofia.h')
h = rep(h, "/* For Emacs:\n", r'''/* ---- leak test only ---- */
#include <stdint.h>
enum { LK_EV = 1, LK_QSESS, LK_QMSG, LK_RUN, LK_NOSESS, LK_DOWN, LK_END, LK_HUP, LK_HUPEND, LK_NEW, LK_DESTROY, LK_BIND, LK_SDEST, LK_HNH, LK_NOPVT };
void lk_add(int w, const void *nh, const void *p, int ev, int st);
void lk_delay(int where);
switch_status_t lk_dump(const char *path);
#define nua_handle_destroy(_n) (lk_add(LK_DESTROY, (_n), 0, 0, __LINE__), (nua_handle_destroy)(_n))
#define nua_handle_bind(_n, _m) (lk_add(LK_BIND, (_n), (_m), 0, __LINE__), (nua_handle_bind)((_n), (_m)))
/* ---- end leak test ---- */

/* For Emacs:
''')
wr('mod_sofia.h', h)

s = rd('sofia.c')
s = rep(s, "static uint32_t DE_THREAD_CNT = 0;\n", r'''/* ---- leak test only ---- */
typedef struct { uint64_t ts; uint64_t nh; uint64_t p; uint32_t tid; uint16_t w; int16_t ev; int32_t st; uint32_t pad; } lk_rec_t;
#define LK_N (1u << 22)
static lk_rec_t *lk_buf; static uint32_t lk_pos; static __thread uint32_t lk_tid;
#include <sys/syscall.h>
#include <sys/mman.h>
#include <time.h>
void lk_add(int w, const void *nh, const void *p, int ev, int st)
{
	lk_rec_t *r; struct timespec t;
	if (!lk_buf) return;
	if (!lk_tid) lk_tid = (uint32_t) syscall(SYS_gettid);
	clock_gettime(CLOCK_MONOTONIC, &t);
	r = &lk_buf[__sync_fetch_and_add(&lk_pos, 1) & (LK_N - 1)];
	r->ts = (uint64_t) t.tv_sec * 1000000000ull + t.tv_nsec; r->nh = (uint64_t)(uintptr_t) nh; r->p = (uint64_t)(uintptr_t) p; r->tid = lk_tid; r->w = w; r->ev = ev; r->st = st; r->pad = 0;
}
static int lk_pm[8], lk_us[8];
void lk_delay(int where) { static __thread unsigned int seed; if (!lk_pm[where]) return; if (!seed) seed = (unsigned int) syscall(SYS_gettid) * 7919u; if ((int)(rand_r(&seed) % 1000) < lk_pm[where]) usleep(lk_us[where]); }
void lk_init(void)
{
	const char *d = getenv("LK_DELAY"); /* where:permille:microseconds,... */
	while (d && *d) { int w, p, u; if (sscanf(d, "%d:%d:%d", &w, &p, &u) == 3 && w > 0 && w < 8) { lk_pm[w] = p; lk_us[w] = u; } if ((d = strchr(d, ','))) d++; }
	{
	void *m = mmap(NULL, sizeof(lk_rec_t) * (size_t) LK_N, PROT_READ | PROT_WRITE, MAP_PRIVATE | MAP_ANONYMOUS | MAP_POPULATE, -1, 0);
	if (m != MAP_FAILED) lk_buf = m;
	}
}
switch_status_t lk_dump(const char *path)
{
	FILE *f = fopen(path, "w"); uint32_t n = lk_pos, i, a = n > LK_N ? n - LK_N : 0;
	if (!f || !lk_buf) return SWITCH_STATUS_FALSE;
	for (i = a; i < n; i++) fwrite(&lk_buf[i & (LK_N - 1)], sizeof(lk_rec_t), 1, f);
	fclose(f);
	return SWITCH_STATUS_SUCCESS;
}
/* ---- end leak test ---- */
static uint32_t DE_THREAD_CNT = 0;
''')
# stack thread: event arrives
s = rep(s, "	uint32_t sess_max = switch_core_session_limit(0);\n\n	switch(event) {\n	case nua_i_terminated:\n", "	uint32_t sess_max = switch_core_session_limit(0);\n\n	lk_add(LK_EV, nh, sofia_private, event, status);\n	switch(event) {\n	case nua_i_terminated:\n")
# stack thread: where it goes
s = rep(s, "			switch_core_session_queue_signal_data(session, de);\n			switch_core_session_rwunlock(session);\n			goto end;\n		}\n	}\n\n	sofia_queue_message(de);\n",
 "			lk_add(LK_QSESS, nh, sofia_private, event, status);\n			lk_delay(2); /* between finding the session and giving it the event */\n			switch_core_session_queue_signal_data(session, de);\n			switch_core_session_rwunlock(session);\n			goto end;\n		}\n	}\n\n	lk_add(LK_QMSG, nh, sofia_private, event, status);\n	sofia_queue_message(de);\n")
# handling starts / the three early exits
s = rep(s, "	profile->last_sip_event = switch_time_now();\n\n	/* sofia_private will be ==", "	profile->last_sip_event = switch_time_now();\n	lk_add(LK_RUN, nh, sofia_private, event, status);\n	if (event == nua_i_state) lk_delay(3);\n	if (event == nua_i_terminated) lk_delay(4);\n\n	/* sofia_private will be ==")
s = rep(s, "				/* we can't find the session it must be hanging up or something else, its too late to do anything with it. */\n", "				/* we can't find the session it must be hanging up or something else, its too late to do anything with it. */\n				lk_add(LK_NOSESS, nh, sofia_private, event, status);\n")
s = rep(s, '"Channel is already hungup.\\n");\n', '"Channel is already hungup.\\n");\n					lk_add(LK_DOWN, nh, sofia_private, event, status);\n')
s = rep(s, "  done:\n\n	if (tech_pvt && tech_pvt->want_event && event == tech_pvt->want_event) {", "  done:\n	lk_add(LK_END, nh, sofia_private, event, status);\n\n	if (tech_pvt && tech_pvt->want_event && event == tech_pvt->want_event) {")
s = rep(s, "		if (!tech_pvt || !tech_pvt->nh) {\n			goto done;\n		}\n\n		if (!r_sdp && (status == 100", "		if (!tech_pvt || !tech_pvt->nh) {\n			lk_add(LK_NOPVT, nh, sofia_private, 0, status);\n			goto done;\n		}\n\n		if (!r_sdp && (status == 100")
wr('sofia.c', s)

s = rd('sofia_glue.c')
i = s.index("		if (!(tech_pvt->nh = nua_handle(tech_pvt->profile->nua, NULL,")
j = s.index("		if (!(sofia_private = su_alloc(nua_handle_get_home(tech_pvt->nh), sizeof(*sofia_private)))) {", i)
s = s[:j] + "		lk_add(LK_NEW, tech_pvt->nh, 0, 0, 0);\n" + s[j:]
wr('sofia_glue.c', s)

s = rd('mod_sofia.c')
s = rep(s, "	switch_mutex_lock(tech_pvt->sofia_mutex);\n\n\n	if (!switch_channel_test_flag(channel, CF_ANSWERED)) {\n		if (switch_channel_direction(channel) == SWITCH_CALL_DIRECTION_OUTBOUND) {\n			tech_pvt->profile->ob_failed_calls++;",
 "	switch_mutex_lock(tech_pvt->sofia_mutex);\n	lk_add(LK_HUP, tech_pvt->nh, tech_pvt->sofia_private, sofia_test_flag(tech_pvt, TFLAG_BYE), cause);\n\n\n	if (!switch_channel_test_flag(channel, CF_ANSWERED)) {\n		if (switch_channel_direction(channel) == SWITCH_CALL_DIRECTION_OUTBOUND) {\n			tech_pvt->profile->ob_failed_calls++;")
i = s.index("switch_status_t sofia_on_hangup(switch_core_session_t *session)\n{"); j = s.index("	switch_mutex_unlock(tech_pvt->sofia_mutex);\n\n	return SWITCH_STATUS_SUCCESS;\n}", i)
s = s[:j] + "	lk_add(LK_HUPEND, tech_pvt->nh, tech_pvt->sofia_private, 0, 0);\n" + s[j:]
k = s.index("	sofia_clear_flag(tech_pvt, TFLAG_IO);\n\n	", i)
s = s[:k] + "	lk_delay(1); /* before the hangup handler gives the handle back */\n" + s[k:]
a = "			sofia_destroy_call_handle(tech_pvt->profile, nh);\n"
if a in s: s = rep(s, a, "			lk_delay(5); /* the hangup handler still uses the handle here */\n" + a)
a = '"%s SOFIA DESTROY\\n", switch_channel_get_name(channel));\n\n	if (tech_pvt) {\n'; k = s.index(a) + len(a)
if s[k:].startswith("		void *data = NULL;\n"): k += len("		void *data = NULL;\n")
s = s[:k] + "		lk_add(LK_SDEST, tech_pvt->nh, tech_pvt->sofia_private, 0, 0);\n" + s[k:]
s = rep(s, "SWITCH_MODULE_LOAD_FUNCTION(mod_sofia_load)\n{", "void lk_init(void);\nSWITCH_STANDARD_API(lkdump_function)\n{\n	if (cmd && !strcmp(cmd, \"control\")) { /* a deliberate use of freed memory: the memory checker has to report it */ su_home_t *h = su_home_new(300); volatile char *c = (char *)h; su_home_unref(h); stream->write_function(stream, \"%d\\n\", (int)c[200]); return SWITCH_STATUS_SUCCESS; }\n	stream->write_function(stream, \"%s\\n\", lk_dump(cmd) == SWITCH_STATUS_SUCCESS ? \"+OK\" : \"-ERR\");\n	return SWITCH_STATUS_SUCCESS;\n}\n\nSWITCH_MODULE_LOAD_FUNCTION(mod_sofia_load)\n{")
s = rep(s, "	memset(&mod_sofia_globals, 0, sizeof(mod_sofia_globals));\n	mod_sofia_globals.destroy_private.destroy_nh = 1;", "	lk_init();\n	memset(&mod_sofia_globals, 0, sizeof(mod_sofia_globals));\n	mod_sofia_globals.destroy_private.destroy_nh = 1;")
s = rep(s, "	sofia_msg_thread_start(0);\n\n	switch_log_printf(SWITCH_CHANNEL_LOG, SWITCH_LOG_DEBUG, \"Waiting for profiles to start\\n\");", "	sofia_msg_thread_start(0);\n	if (getenv(\"LK_THREADS\")) { int lk_n = atoi(getenv(\"LK_THREADS\")); if (lk_n > 1) sofia_msg_thread_start(lk_n - 1); }\n\n	switch_log_printf(SWITCH_CHANNEL_LOG, SWITCH_LOG_DEBUG, \"Waiting for profiles to start\\n\");")
s = rep(s, "	switch_queue_create(&mod_sofia_globals.msg_queue, ", "	if (getenv(\"LK_THREADS\") && atoi(getenv(\"LK_THREADS\")) > mod_sofia_globals.max_msg_queues) mod_sofia_globals.max_msg_queues = atoi(getenv(\"LK_THREADS\"));\n	switch_queue_create(&mod_sofia_globals.msg_queue, ")
s = rep(s, '	SWITCH_ADD_API(api_interface, "sofia", "Sofia Controls", sofia_function, "<cmd> <args>");', '	SWITCH_ADD_API(api_interface, "lkdump", "leak test", lkdump_function, "<file>");\n	SWITCH_ADD_API(api_interface, "sofia", "Sofia Controls", sofia_function, "<cmd> <args>");')
wr('mod_sofia.c', s)
print('mod_sofia instrumented')
