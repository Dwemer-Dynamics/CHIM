// NetworkSelfTest implementation. See NetworkSelfTest.h. Uses Winsock directly so the test takes the
// same path as cpp-httplib, which is what a hook inside the process intercepts.

#include "net/NetworkSelfTest.h"

#include <httplib.h>
#include <spdlog/spdlog.h>

#include <winsock2.h>
#include <ws2tcpip.h>
#include <windows.h>

#include <array>
#include <cstdint>
#include <cstring>

namespace chim {
    namespace {
        // Each step of the loopback test may wait this long. Loopback answers in microseconds.
        constexpr long STEP_TIMEOUT_MS = 1000;
        // Trampolines can chain a jump into a relay page and then into the hook's own module.
        constexpr int MAX_JUMPS = 3;
        constexpr std::size_t MAX_MODULE_NAME = 64;
        constexpr char PROBE_BYTE = 'C';

        // Closes the socket when the test leaves, on every path.
        struct SocketHandle {
            SOCKET value = INVALID_SOCKET;
            ~SocketHandle() {
                if (value != INVALID_SOCKET) {
                    closesocket(value);
                }
            }
        };

        // Waits until argSocket is readable (or writable, for a pending connect). A connect that
        // fails reports through the except set, which counts as not ready.
        bool waitReady(SOCKET argSocket, bool argWrite) {
            fd_set ready;
            fd_set failed;
            FD_ZERO(&ready);
            FD_ZERO(&failed);
            FD_SET(argSocket, &ready);
            FD_SET(argSocket, &failed);
            timeval timeout{STEP_TIMEOUT_MS / 1000, (STEP_TIMEOUT_MS % 1000) * 1000};
            const int count = select(0, argWrite ? nullptr : &ready, argWrite ? &ready : nullptr, &failed, &timeout);
            return count > 0 && FD_ISSET(argSocket, &ready) && !FD_ISSET(argSocket, &failed);
        }

        // Opens a listener on 127.0.0.1, connects to it and sends one byte. A hook that fakes
        // connect() lets the client side "succeed" while the listener never sees the connection.
        NetworkSelfTest::Loopback testLoopback() {
            using Loopback = NetworkSelfTest::Loopback;
            SocketHandle listener{socket(AF_INET, SOCK_STREAM, IPPROTO_TCP)};
            sockaddr_in address{};
            address.sin_family = AF_INET;
            address.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
            int length = sizeof(address);
            if (listener.value == INVALID_SOCKET || bind(listener.value, reinterpret_cast<sockaddr*>(&address), length) != 0 ||
                listen(listener.value, 1) != 0 || getsockname(listener.value, reinterpret_cast<sockaddr*>(&address), &length) != 0) {
                return Loopback::SKIPPED;
            }

            SocketHandle client{socket(AF_INET, SOCK_STREAM, IPPROTO_TCP)};
            u_long nonBlocking = 1;
            if (client.value == INVALID_SOCKET || ioctlsocket(client.value, FIONBIO, &nonBlocking) != 0) {
                return Loopback::SKIPPED;
            }
            if (connect(client.value, reinterpret_cast<sockaddr*>(&address), length) != 0) {
                if (WSAGetLastError() != WSAEWOULDBLOCK || !waitReady(client.value, true)) {
                    return Loopback::FAILED;
                }
            }
            int socketError = 0;
            int errorLength = sizeof(socketError);
            if (getsockopt(client.value, SOL_SOCKET, SO_ERROR, reinterpret_cast<char*>(&socketError), &errorLength) != 0 || socketError != 0) {
                return Loopback::FAILED;
            }
            const char sent = PROBE_BYTE;
            if (send(client.value, &sent, 1, 0) != 1 && WSAGetLastError() != WSAEWOULDBLOCK) {
                return Loopback::FAILED;
            }

            // The decisive part: the connection and its byte must arrive at our own listener.
            if (!waitReady(listener.value, false)) {
                return Loopback::FAILED;
            }
            SocketHandle accepted{accept(listener.value, nullptr, nullptr)};
            if (accepted.value == INVALID_SOCKET || !waitReady(accepted.value, false)) {
                return Loopback::FAILED;
            }
            char received = 0;
            return recv(accepted.value, &received, 1, 0) == 1 && received == PROBE_BYTE ? Loopback::PASSED : Loopback::FAILED;
        }

        // True when argSize bytes at argAddress are committed, readable memory.
        bool readable(const void* argAddress, std::size_t argSize) {
            MEMORY_BASIC_INFORMATION info{};
            if (VirtualQuery(argAddress, &info, sizeof(info)) != sizeof(info) || info.State != MEM_COMMIT ||
                (info.Protect & (PAGE_NOACCESS | PAGE_GUARD)) != 0) {
                return false;
            }
            const auto end = static_cast<const std::uint8_t*>(info.BaseAddress) + info.RegionSize;
            return static_cast<const std::uint8_t*>(argAddress) + argSize <= end;
        }

        // Decodes the x64 jump forms hooking libraries write over a function's first bytes, and
        // returns where the jump lands, or nullptr when the code does not start with one.
        const std::uint8_t* jumpTarget(const std::uint8_t* argCode) {
            constexpr std::size_t LONGEST = 13;
            if (!readable(argCode, LONGEST)) {
                return nullptr;
            }
            std::int32_t offset = 0;
            std::uintptr_t absolute = 0;
            if (argCode[0] == 0xE9) {
                // jmp rel32
                std::memcpy(&offset, argCode + 1, sizeof(offset));
                return argCode + 5 + offset;
            }
            if (argCode[0] == 0xFF && argCode[1] == 0x25) {
                // jmp [rip+disp32]: the target is stored in memory next to the code.
                std::memcpy(&offset, argCode + 2, sizeof(offset));
                const auto* slot = argCode + 6 + offset;
                if (!readable(slot, sizeof(absolute))) {
                    return nullptr;
                }
                std::memcpy(&absolute, slot, sizeof(absolute));
                return reinterpret_cast<const std::uint8_t*>(absolute);
            }
            if (argCode[0] == 0x48 && argCode[1] == 0xB8 && argCode[10] == 0xFF && argCode[11] == 0xE0) {
                // mov rax, imm64; jmp rax
                std::memcpy(&absolute, argCode + 2, sizeof(absolute));
                return reinterpret_cast<const std::uint8_t*>(absolute);
            }
            if (argCode[0] == 0x49 && argCode[1] == 0xBB && argCode[10] == 0x41 && argCode[11] == 0xFF && argCode[12] == 0xE3) {
                // mov r11, imm64; jmp r11
                std::memcpy(&absolute, argCode + 2, sizeof(absolute));
                return reinterpret_cast<const std::uint8_t*>(absolute);
            }
            return nullptr;
        }

        // File name of the module that contains argAddress; empty when it lies outside every module.
        std::string moduleName(const void* argAddress) {
            HMODULE module = nullptr;
            if (!GetModuleHandleExW(GET_MODULE_HANDLE_EX_FLAG_FROM_ADDRESS | GET_MODULE_HANDLE_EX_FLAG_UNCHANGED_REFCOUNT,
                    static_cast<LPCWSTR>(argAddress), &module)) {
                return {};
            }
            std::array<wchar_t, MAX_PATH> path{};
            const auto size = GetModuleFileNameW(module, path.data(), static_cast<DWORD>(path.size()));
            if (size == 0 || size >= path.size()) {
                return "(unknown module)";
            }
            std::wstring_view file(path.data(), size);
            file = file.substr(file.find_last_of(L"\\/") + 1);
            // The name goes into a log and an on-screen dialog, so keep plain printable ASCII only.
            std::string name;
            for (const wchar_t character : file.substr(0, MAX_MODULE_NAME)) {
                name += character >= 0x20 && character < 0x7F ? static_cast<char>(character) : '?';
            }
            return name;
        }

        // Looks at the Winsock functions a request goes through and names the first one whose code
        // jumps into another module.
        std::string findHook() {
            const auto winsock = GetModuleHandleW(L"ws2_32.dll");
            if (!winsock) {
                return {};
            }
            for (const char* function : {"connect", "WSAConnect", "send", "WSASend"}) {
                const auto* code = reinterpret_cast<const std::uint8_t*>(GetProcAddress(winsock, function));
                if (!code) {
                    continue;
                }
                // Follow relay pages outside any module until the jump reaches one.
                const std::uint8_t* target = jumpTarget(code);
                for (int jump = 1; target && jump < MAX_JUMPS && moduleName(target).empty(); ++jump) {
                    const auto* next = jumpTarget(target);
                    if (!next) {
                        break;
                    }
                    target = next;
                }
                if (!target) {
                    continue;
                }
                auto name = moduleName(target);
                if (name.empty()) {
                    name = "(unknown module)";
                }
                if (_stricmp(name.c_str(), "ws2_32.dll") != 0) {
                    return std::string(function) + ":" + name;
                }
            }
            return {};
        }

        const char* loopbackName(NetworkSelfTest::Loopback argLoopback) {
            switch (argLoopback) {
                case NetworkSelfTest::Loopback::PASSED:
                    return "passed";
                case NetworkSelfTest::Loopback::FAILED:
                    return "failed";
                default:
                    return "skipped";
            }
        }
    }

    NetworkSelfTest::Result NetworkSelfTest::run() {
        // Winsock counts its users, so this start and cleanup pair leaves the clients' own untouched.
        WSADATA data{};
        if (WSAStartup(MAKEWORD(2, 2), &data) != 0) {
            spdlog::warn("network_self_test result=skipped reason=winsock_start_failed");
            return {};
        }
        Result result;
        result.hook = findHook();
        result.loopback = testLoopback();
        WSACleanup();
        spdlog::log(result.blocked() ? spdlog::level::warn : spdlog::level::info, "network_self_test result={} loopback={} hook={}",
            result.blocked() ? "blocked" : "ok", loopbackName(result.loopback), result.hook.empty() ? "none" : result.hook);
        return result;
    }

    bool NetworkSelfTest::isSilentWriteFailure(std::string_view argError) {
        // Compared with the library's own text, so a reworded message cannot silently stop matching.
        return argError == httplib::to_string(httplib::Error::Write);
    }
}
