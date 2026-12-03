<?php

/*
 * Copyright 2026 Jasper Weyne
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

declare(strict_types=1);

namespace UnWasm\Wasi;

/** WASI preview1 error numbers (`errno`). */
enum Errno: int
{
    case SUCCESS = 0;
    /** `2big`: argument list too long. */
    case TOOBIG = 1;
    case ACCES = 2;
    case ADDRINUSE = 3;
    case ADDRNOTAVAIL = 4;
    case AFNOSUPPORT = 5;
    case AGAIN = 6;
    case ALREADY = 7;
    case BADF = 8;
    case BADMSG = 9;
    case BUSY = 10;
    case CANCELED = 11;
    case CHILD = 12;
    case CONNABORTED = 13;
    case CONNREFUSED = 14;
    case CONNRESET = 15;
    case DEADLK = 16;
    case DESTADDRREQ = 17;
    case DOM = 18;
    case DQUOT = 19;
    case EXIST = 20;
    case FAULT = 21;
    case FBIG = 22;
    case HOSTUNREACH = 23;
    case IDRM = 24;
    case ILSEQ = 25;
    case INPROGRESS = 26;
    case INTR = 27;
    case INVAL = 28;
    case IO = 29;
    case ISCONN = 30;
    case ISDIR = 31;
    case LOOP = 32;
    case MFILE = 33;
    case MLINK = 34;
    case MSGSIZE = 35;
    case MULTIHOP = 36;
    case NAMETOOLONG = 37;
    case NETDOWN = 38;
    case NETRESET = 39;
    case NETUNREACH = 40;
    case NFILE = 41;
    case NOBUFS = 42;
    case NODEV = 43;
    case NOENT = 44;
    case NOEXEC = 45;
    case NOLCK = 46;
    case NOLINK = 47;
    case NOMEM = 48;
    case NOMSG = 49;
    case NOPROTOOPT = 50;
    case NOSPC = 51;
    case NOSYS = 52;
    case NOTCONN = 53;
    case NOTDIR = 54;
    case NOTEMPTY = 55;
    case NOTRECOVERABLE = 56;
    case NOTSOCK = 57;
    case NOTSUP = 58;
    case NOTTY = 59;
    case NXIO = 60;
    case OVERFLOW = 61;
    case OWNERDEAD = 62;
    case PERM = 63;
    case PIPE = 64;
    case PROTO = 65;
    case PROTONOSUPPORT = 66;
    case PROTOTYPE = 67;
    case RANGE = 68;
    case ROFS = 69;
    case SPIPE = 70;
    case SRCH = 71;
    case STALE = 72;
    case TIMEDOUT = 73;
    case TXTBSY = 74;
    case XDEV = 75;
    case NOTCAPABLE = 76;
}
