"""Run the trusted converter with a private writable stage and no network or child processes."""
from __future__ import annotations

import argparse
import ctypes
import errno
import fcntl
import os
import platform
import stat
import sys
from pathlib import Path


# Linux's generic syscall table, shared by the supported 64-bit architectures.
CLOSE_RANGE = 436
IO_URING_SETUP = 425
LANDLOCK_CREATE_RULESET = 444
LANDLOCK_ADD_RULE = 445
LANDLOCK_RESTRICT_SELF = 446
LANDLOCK_CREATE_RULESET_VERSION = 1
LANDLOCK_RULE_PATH_BENEATH = 1
PR_SET_NO_NEW_PRIVS = 38
PR_SET_DUMPABLE = 4

FS_READ_FILE = 1 << 2
FS_READ_DIR = 1 << 3
FS_READ = FS_READ_FILE | FS_READ_DIR
FS_WRITE_FILE = 1 << 1
FS_REMOVE_DIR = 1 << 4
FS_REMOVE_FILE = 1 << 5
FS_MAKE_DIR = 1 << 7
FS_MAKE_REG = 1 << 8
FS_REFER = 1 << 13
FS_TRUNCATE = 1 << 14
STAGE_ACCESS = FS_READ | FS_WRITE_FILE | FS_REMOVE_DIR | FS_REMOVE_FILE | FS_MAKE_DIR | FS_MAKE_REG | FS_REFER | FS_TRUNCATE

SECCOMP_ALLOW = 0x7FFF0000
SECCOMP_ERRNO = 0x00050000
SECCOMP_ARG_EQUALS = 4
# Default deny. An unknown syscall, socket creation, io_uring, process creation,
# signaling other processes and filesystem namespace changes are all blocked.
PARSER_SYSCALLS = (
    'access', 'brk', 'clock_gettime', 'clock_getres', 'close', 'faccessat', 'faccessat2',
    'fstat', 'fstatfs', 'futex', 'getcwd', 'getdents64', 'getegid', 'geteuid',
    'getgid', 'getpid', 'getppid', 'getrandom', 'getrlimit', 'gettid', 'gettimeofday',
    'getuid', 'lseek', 'madvise', 'mmap', 'mprotect', 'mremap', 'munmap',
    'newfstatat', 'openat', 'pread64', 'read', 'readlink', 'readlinkat',
    'rseq', 'rt_sigaction', 'rt_sigprocmask', 'rt_sigreturn', 'sched_getaffinity',
    'sched_yield', 'setrlimit', 'sigaltstack', 'stat', 'statfs', 'statx', 'sysinfo',
    'uname', 'unlinkat', 'write', 'writev', 'exit', 'exit_group',
)


class Ruleset(ctypes.Structure):
    _fields_ = [('handled_access_fs', ctypes.c_uint64), ('handled_access_net', ctypes.c_uint64)]


class Beneath(ctypes.Structure):
    _pack_ = 1
    _fields_ = [('allowed_access', ctypes.c_uint64), ('parent_fd', ctypes.c_int32)]


class SeccompArgument(ctypes.Structure):
    _fields_ = [('index', ctypes.c_uint), ('operator', ctypes.c_int), ('value', ctypes.c_uint64), ('unused', ctypes.c_uint64)]


def checked(result):
    if result < 0:
        raise OSError(ctypes.get_errno(), 'sandbox setup failed')
    return result


def read_only_runtime():
    candidates = ['/usr/lib', '/usr/lib64', '/usr/local/lib', '/usr/share/fonts', '/etc/fonts', '/etc/ld.so.cache']
    return sorted({Path(path).resolve(strict=True) for path in candidates if Path(path).exists()})


def restrict_files(libc, rules, stage):
    abi = checked(libc.syscall(LANDLOCK_CREATE_RULESET, None, 0, LANDLOCK_CREATE_RULESET_VERSION))
    if abi < 3:
        raise RuntimeError('Landlock ABI 3 is required')

    # ABI 3 handles truncate. ABI 5 also makes device ioctls denyable.
    files = (1 << (16 if abi >= 5 else 15)) - 1
    attr = Ruleset(files, 3 if abi >= 4 else 0)
    size = ctypes.sizeof(attr) if abi >= 4 else ctypes.sizeof(ctypes.c_uint64)
    ruleset = checked(libc.syscall(LANDLOCK_CREATE_RULESET, ctypes.byref(attr), size, 0))
    try:
        for path in [*rules, stage]:
            descriptor = os.open(path, os.O_PATH | os.O_CLOEXEC)
            try:
                access = STAGE_ACCESS if path == stage else FS_READ if path.is_dir() else FS_READ_FILE
                record = Beneath(access, descriptor)
                checked(libc.syscall(LANDLOCK_ADD_RULE, ruleset, LANDLOCK_RULE_PATH_BENEATH, ctypes.byref(record), 0))
            finally:
                os.close(descriptor)
        checked(libc.syscall(LANDLOCK_RESTRICT_SELF, ruleset, 0))
    finally:
        os.close(ruleset)


def prepare_seccomp():
    lib = ctypes.CDLL('libseccomp.so.2')
    lib.seccomp_init.argtypes = [ctypes.c_uint32]
    lib.seccomp_init.restype = ctypes.c_void_p
    lib.seccomp_rule_add.argtypes = [ctypes.c_void_p, ctypes.c_uint32, ctypes.c_int, ctypes.c_uint]
    lib.seccomp_rule_add_array.argtypes = [ctypes.c_void_p, ctypes.c_uint32, ctypes.c_int, ctypes.c_uint, ctypes.POINTER(SeccompArgument)]
    lib.seccomp_syscall_resolve_name.argtypes = [ctypes.c_char_p]
    lib.seccomp_load.argtypes = [ctypes.c_void_p]
    lib.seccomp_release.argtypes = [ctypes.c_void_p]
    lib.seccomp_release.restype = None
    context = lib.seccomp_init(SECCOMP_ERRNO | errno.EPERM)
    if not context:
        raise RuntimeError('seccomp filter unavailable')
    try:
        for name in PARSER_SYSCALLS:
            number = lib.seccomp_syscall_resolve_name(name.encode('ascii'))
            if number >= 0 and lib.seccomp_rule_add(context, SECCOMP_ALLOW, number, 0) != 0:
                raise RuntimeError('seccomp rule unavailable')
        # Resource limits apply only to this process. File controls may inspect
        # or duplicate its own descriptors without assigning signal recipients.
        restricted = {
            b'prlimit64': (0, [0]),
            b'fcntl': (1, [fcntl.F_GETFD, fcntl.F_SETFD, fcntl.F_GETFL, fcntl.F_DUPFD, fcntl.F_DUPFD_CLOEXEC]),
        }
        for name, (index, values) in restricted.items():
            number = lib.seccomp_syscall_resolve_name(name)
            if number < 0:
                raise RuntimeError('restricted seccomp syscall unavailable')
            for value in values:
                lookup = SeccompArgument(index, SECCOMP_ARG_EQUALS, value, 0)
                if lib.seccomp_rule_add_array(context, SECCOMP_ALLOW, number, 1, ctypes.byref(lookup)) != 0:
                    raise RuntimeError('restricted seccomp rule unavailable')
    except BaseException:
        lib.seccomp_release(context)
        raise
    return lib, context


def lock_down(stage, converter, dependencies):
    if platform.machine() not in {'x86_64', 'aarch64'} or os.geteuid() == 0:
        raise RuntimeError('supported non-root Linux runtime required')
    for descriptor in (0, 1, 2):
        mode = os.fstat(descriptor).st_mode
        if not (stat.S_ISFIFO(mode) or stat.S_ISCHR(mode)):
            raise RuntimeError('sandbox requires pipe or terminal standard I/O')

    snapshot = stage.stat()
    if not stage.is_dir() or snapshot.st_uid != os.geteuid() or snapshot.st_mode & 0o077:
        raise RuntimeError('worker stage is not private')

    runtime = read_only_runtime()
    if any(stage.is_relative_to(root) or root.is_relative_to(stage) for root in [*runtime, converter, dependencies]):
        raise RuntimeError('runtime overlaps the private stage')

    libc = ctypes.CDLL(None, use_errno=True)
    libc.syscall.restype = ctypes.c_long
    checked(libc.syscall(CLOSE_RANGE, ctypes.c_uint(3), ctypes.c_uint(0xFFFFFFFF), ctypes.c_uint(0)))
    os.environ.clear()
    os.umask(0o077)
    os.chdir(stage)
    checked(libc.prctl(PR_SET_DUMPABLE, 0, 0, 0, 0))
    checked(libc.prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0))
    lib, context = prepare_seccomp()
    restrict_files(libc, [*runtime, converter, dependencies], stage)
    try:
        if lib.seccomp_load(context) != 0:
            raise RuntimeError('seccomp load failed')
    finally:
        lib.seccomp_release(context)

    # Isolated Python starts with no user site and no current directory imports.
    sys.dont_write_bytecode = True
    sys.path[:0] = [str(converter), str(dependencies)]


def require_denial(action, errors=(errno.EACCES, errno.EPERM)):
    try:
        action()
    except OSError as error:
        if error.errno in errors:
            return
        raise
    raise RuntimeError('sandbox probe attempted an operation that was permitted')


def probe(stage, converter, dependencies, outside):
    import socket

    # Both the trusted converter and the pinned PDFium wheel must be readable.
    import convert
    import pdf_vector
    import pypdfium2

    if not Path(pypdfium2.__file__).resolve().is_relative_to(dependencies):
        raise RuntimeError('PDFium did not come from the pinned runtime directory')

    def open_close(path, flags):
        os.close(os.open(path, flags, 0o600))

    readonly_denial = (errno.EACCES, errno.EPERM, errno.EROFS)
    require_denial(lambda: open_close('/etc/passwd', os.O_RDONLY))
    require_denial(lambda: open_close(converter / 'convert.py', os.O_WRONLY), readonly_denial)
    require_denial(lambda: open_close(dependencies / 'pypdfium2' / '__init__.py', os.O_WRONLY), readonly_denial)
    require_denial(lambda: open_close(outside, os.O_RDONLY))
    require_denial(lambda: open_close(outside, os.O_RDWR), readonly_denial)
    require_denial(lambda: socket.socket(socket.AF_INET, socket.SOCK_STREAM).close())
    require_denial(lambda: socket.socket(socket.AF_UNIX, socket.SOCK_STREAM).close())
    require_denial(lambda: os.posix_spawn('/usr/bin/true', ['/usr/bin/true'], {}))
    libc = ctypes.CDLL(None, use_errno=True)
    require_denial(lambda: checked(libc.syscall(IO_URING_SETUP, 1, None)))
    (stage / 'sandbox-probe').write_bytes(b'private stage writable')


def cli(options, stage):
    if not options.converter_arguments or options.converter_arguments[0] != '/converter/convert.py':
        raise RuntimeError('expected converter entry point')

    def local(argument):
        if not argument.startswith('/work/'):
            return argument
        name = argument.removeprefix('/work/')
        if not name or Path(name).name != name or name in {'.', '..'}:
            raise RuntimeError('invalid staged path')
        return str(stage / name)

    sys.argv = ['convert.py', *(local(argument) for argument in options.converter_arguments[1:])]
    from convert import main

    return main()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--stage', type=Path, required=True)
    parser.add_argument('--dependencies', type=Path, required=True)
    parser.add_argument('--probe', action='store_true')
    parser.add_argument('converter_arguments', nargs=argparse.REMAINDER)
    options = parser.parse_args()
    if options.converter_arguments[:1] == ['--']:
        options.converter_arguments.pop(0)
    try:
        converter = Path(__file__).resolve(strict=True).parent
        stage = options.stage.resolve(strict=True)
        dependencies = options.dependencies.resolve(strict=True)
        if not dependencies.is_dir():
            raise RuntimeError('missing read-only dependency directory')
        outside = stage.parent / 'outside.probe'
        if options.probe and (not outside.is_file() or outside.is_symlink() or not os.access(outside, os.R_OK | os.W_OK)):
            raise RuntimeError('missing accessible probe file outside the stage')
        lock_down(stage, converter, dependencies)
        if options.probe:
            probe(stage, converter, dependencies, outside)
            return 0
        return cli(options, stage)
    except (ImportError, OSError, RuntimeError, ValueError):
        print('3d-plan-linux-sandbox-unavailable', file=sys.stderr)
        return 4


if __name__ == '__main__':
    sys.exit(main())
