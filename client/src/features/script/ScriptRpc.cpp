// NPC script calls on the game side. See ScriptRpc.h. A call's arguments are checked against the function's live
// Papyrus signature before anything runs, so a bad call is refused with a message the assistant can read instead of
// a Papyrus log error.

#include "features/script/ScriptRpc.h"

#include "core/Text.h"
#include "features/assistant/ConsoleCommand.h"
#include "features/references/ReferenceResolver.h"
#include "features/rpc/ScheduleClockRpc.h"
#include "skyrim/GameTask.h"
#include "skyrim/PluginForms.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cmath>
#include <cstring>
#include <optional>
#include <string_view>
#include <thread>
#include <utility>

namespace chim {
    namespace {
        using RE::BSScript::IFunction;
        using RE::BSScript::ObjectTypeInfo;
        using RE::BSScript::TypeInfo;
        using RE::BSScript::Variable;
        using ClassPtr = RE::BSTSmartPointer<ObjectTypeInfo>;
        using ObjectPtr = RE::BSTSmartPointer<RE::BSScript::Object>;

        constexpr std::size_t ID_MAX = 128;
        constexpr std::size_t NAME_MAX = 128;
        constexpr std::size_t STRING_MAX = 4000;
        constexpr std::size_t DESCRIBE_MAX = 400;
        constexpr std::size_t CONDITION_CALLS_MAX = 8;
        // A round still waiting on a call this long after the deadline is given up (a latent call that never returns).
        constexpr std::chrono::milliseconds STUCK_ROUND{5000};

        // A call or watch id: 1 to ID_MAX letters, digits, '.', '_', ':' or '-'.
        std::optional<std::string> idOf(const nlohmann::json& argParams, const char* argField) {
            const auto value = argParams.find(argField);
            if (value == argParams.end() || !value->is_string()) {
                return std::nullopt;
            }
            const auto& id = value->get_ref<const std::string&>();
            if (id.empty() || id.size() > ID_MAX) {
                return std::nullopt;
            }
            for (const auto character : id) {
                const bool allowed = (character >= 'a' && character <= 'z') || (character >= 'A' && character <= 'Z') ||
                                     (character >= '0' && character <= '9') || character == '.' || character == '_' || character == ':' ||
                                     character == '-';
                if (!allowed) {
                    return std::nullopt;
                }
            }
            return id;
        }

        // A script or function name: 1 to NAME_MAX letters, digits or '_', as Papyrus allows.
        std::optional<std::string> nameOf(const nlohmann::json& argValue) {
            if (!argValue.is_string()) {
                return std::nullopt;
            }
            const auto& name = argValue.get_ref<const std::string&>();
            if (name.empty() || name.size() > NAME_MAX) {
                return std::nullopt;
            }
            for (const auto character : name) {
                const bool allowed = (character >= 'a' && character <= 'z') || (character >= 'A' && character <= 'Z') ||
                                     (character >= '0' && character <= '9') || character == '_';
                if (!allowed) {
                    return std::nullopt;
                }
            }
            return name;
        }

        bool sameName(const char* argLeft, std::string_view argRight) {
            // Papyrus names ignore case.
            return argLeft && argRight.size() == std::strlen(argLeft) && _strnicmp(argLeft, argRight.data(), argRight.size()) == 0;
        }

        RE::BSScript::Internal::VirtualMachine* machine() {
            // The game's one Papyrus virtual machine; null only before it is created.
            return RE::BSScript::Internal::VirtualMachine::GetSingleton();
        }

        // The script class named argName, loaded and linked when needed, or null.
        ClassPtr classNamed(std::string_view argName) {
            ClassPtr type;
            auto* vm = machine();
            if (!vm || !vm->GetScriptObjectType(RE::BSFixedString(std::string(argName).c_str()), type) || !type) {
                return nullptr;
            }
            return type;
        }

        // True when argChild is argAncestor or extends it.
        bool extends(const ObjectTypeInfo* argChild, const ObjectTypeInfo* argAncestor) {
            for (auto* type = argChild; type; type = type->GetParent()) {
                if (type == argAncestor || sameName(type->GetName(), argAncestor->GetName())) {
                    return true;
                }
            }
            return false;
        }

        // The game form type of the nearest class in argType's chain the engine binds to forms (Actor, Quest, Form...).
        std::optional<RE::VMTypeID> nativeTypeOf(const ObjectTypeInfo* argType) {
            auto* vm = machine();
            for (auto* type = argType; vm && type; type = type->GetParent()) {
                RE::VMTypeID id = 0;
                if (vm->GetTypeIDForScriptObject(RE::BSFixedString(type->GetName()), id)) {
                    return id;
                }
            }
            return std::nullopt;
        }

        // The class the engine binds argForm to (its own form type), or null for a form Papyrus has no script for.
        ClassPtr classOfForm(const RE::TESForm& argForm) {
            ClassPtr type;
            auto* vm = machine();
            if (!vm || !vm->GetScriptObjectType(static_cast<RE::VMTypeID>(argForm.GetFormType()), type)) {
                return nullptr;
            }
            return type;
        }

        // Finds argName on argType: a global function of that script, or a member function of it or a parent.
        IFunction* functionOf(ObjectTypeInfo& argType, std::string_view argName, bool argStatic) {
            if (argStatic) {
                auto* functions = argType.GetGlobalFuncIter();
                for (std::uint32_t index = 0; functions && index < argType.GetNumGlobalFuncs(); ++index) {
                    if (functions[index].func && sameName(functions[index].func->GetName().c_str(), argName)) {
                        return functions[index].func.get();
                    }
                }
                return nullptr;
            }
            for (auto* type = &argType; type; type = type->GetParent()) {
                auto* functions = type->GetMemberFuncIter();
                for (std::uint32_t index = 0; functions && index < type->GetNumMemberFuncs(); ++index) {
                    if (functions[index].func && sameName(functions[index].func->GetName().c_str(), argName)) {
                        return functions[index].func.get();
                    }
                }
            }
            return nullptr;
        }

        // "Float GetActorValuePercentage(String asValueName)", with "global" for a static function.
        std::string signatureOf(IFunction& argFunction) {
            std::string text = argFunction.GetReturnType().TypeAsString() + " " + argFunction.GetName().c_str() + "(";
            for (std::uint32_t index = 0; index < argFunction.GetParamCount(); ++index) {
                RE::BSFixedString name;
                TypeInfo type;
                argFunction.GetParam(index, name, type);
                text += (index ? ", " : "") + type.TypeAsString() + " " + name.c_str();
            }
            text += ")";
            if (argFunction.GetIsStatic()) {
                text += " global";
            }
            if (argFunction.GetIsNative()) {
                text += " native";
            }
            return text;
        }

        // A form's plugin and local id (runtime forms: plugin "" and the full id), as formOf reads them.
        nlohmann::json formIdJson(const RE::TESForm& argForm) {
            const auto formId = argForm.GetFormID();
            const bool runtime = ReferenceResolver::isRuntimeForm(formId);
            return {{"plugin", runtime ? std::string() : ReferenceResolver::owningPlugin(formId)},
                {"id", ReferenceResolver::toRid(runtime ? formId : ReferenceResolver::localFormId(formId))}};
        }

        // A form as JSON: formIdJson and its name; a reference also gives its base, so script.refs.check can tell a
        // runtime id that a load gave to another form.
        nlohmann::json formJson(RE::TESForm& argForm) {
            auto value = formIdJson(argForm);
            auto* reference = argForm.AsReference();
            const auto name = reference ? Text::from(reference->GetDisplayFullName()) : Text::from(argForm.GetName());
            if (!name.empty()) {
                value["name"] = Text::limit(name, 80);
            }
            if (const auto* base = reference ? reference->GetBaseObject() : nullptr) {
                value["base"] = formIdJson(*base);
            }
            return value;
        }

        // A Papyrus value as JSON. Forms become formJson; other objects (aliases, effects) only their class name.
        // Runs on the virtual machine's thread when a call returns, so it reads only the value and the form table.
        nlohmann::json valueOf(const Variable& argValue) {
            if (argValue.IsNoneObject() || argValue.GetType().GetRawType() == TypeInfo::RawType::kNone) {
                return nullptr;
            }
            if (argValue.IsInt()) {
                return argValue.GetSInt();
            }
            if (argValue.IsFloat()) {
                const auto number = argValue.GetFloat();
                return std::isfinite(number) ? nlohmann::json(number) : nlohmann::json(nullptr);
            }
            if (argValue.IsBool()) {
                return argValue.GetBool();
            }
            if (argValue.IsString()) {
                return Text::limit(std::string(argValue.GetString()), STRING_MAX);
            }
            if (argValue.IsObject()) {
                const auto object = argValue.GetObject();
                auto* vm = machine();
                auto* policy = vm ? vm->GetObjectHandlePolicy() : nullptr;
                auto* type = object ? object->GetTypeInfo() : nullptr;
                const auto native = type ? nativeTypeOf(type) : std::nullopt;
                if (!policy || !native) {
                    return nullptr;
                }
                if (*native < static_cast<RE::VMTypeID>(RE::FormType::Max)) {
                    auto* form = static_cast<RE::TESForm*>(policy->GetObjectForHandle(*native, object->GetHandle()));
                    return form ? formJson(*form) : nlohmann::json(nullptr);
                }
                return nlohmann::json{{"object", type->GetName()}};
            }
            if (argValue.IsArray()) {
                auto list = nlohmann::json::array();
                const auto array = argValue.GetArray();
                for (std::size_t index = 0; array && index < array->size() && index < ScriptRpc::MAX_ARRAY; ++index) {
                    list.push_back(valueOf((*array)[static_cast<std::uint32_t>(index)]));
                }
                return list;
            }
            return nullptr;
        }

        // Packs argForm as a value of the Papyrus class argClass: the engine's own binding for a native class (Actor,
        // ObjectReference, Form...), or the script of that name attached to the form. Empty text on success.
        std::string packForm(RE::TESForm& argForm, ObjectTypeInfo& argClass, Variable& argOut) {
            auto* vm = machine();
            auto* policy = vm ? vm->GetObjectHandlePolicy() : nullptr;
            const auto formClass = classOfForm(argForm);
            const auto classNative = nativeTypeOf(&argClass);
            if (!policy || !formClass || !classNative) {
                return std::string("is of type ") + (formClass ? formClass->GetName() : "none Papyrus can use") + ", which cannot be passed as " + argClass.GetName();
            }
            RE::VMTypeID classId = 0;
            const bool isNative = vm->GetTypeIDForScriptObject(RE::BSFixedString(argClass.GetName()), classId);
            if (isNative) {
                if (!extends(formClass.get(), &argClass)) {
                    return std::string("is of type ") + formClass->GetName() + ", not " + argClass.GetName();
                }
                RE::BSScript::PackHandle(&argOut, &argForm, classId);
                return argOut.IsNoneObject() ? std::string("could not be bound as ") + argClass.GetName() + " by the game" : std::string();
            }
            ObjectPtr object;
            const auto handle = policy->GetHandleForObject(static_cast<RE::VMTypeID>(argForm.GetFormType()), &argForm);
            if (!vm->FindBoundObject(handle, argClass.GetName(), object) || !object) {
                return std::string("has no ") + argClass.GetName() + " script attached";
            }
            argOut.SetObject(object);
            return {};
        }

        // Turns one JSON argument into the Papyrus type argType: numbers, booleans, strings, null, forms and arrays of
        // them. A number is accepted for a Bool or String, as Papyrus casts them. Empty text on success.
        std::string packValue(const nlohmann::json& argValue, const TypeInfo& argType, Variable& argOut) {
            if (argType.IsArray()) {
                if (argValue.is_null()) {
                    argOut = Variable(argType);
                    return {};
                }
                if (!argValue.is_array() || argValue.size() > ScriptRpc::MAX_ARRAY) {
                    return "must be a list of at most 128 values";
                }
                const auto element = argType.GetElementTypeOfArray();
                RE::BSTSmartPointer<RE::BSScript::Array> array;
                auto* vm = machine();
                if (!vm || !vm->CreateArray(element, static_cast<std::uint32_t>(argValue.size()), array) || !array) {
                    return "the game could not make the list";
                }
                for (std::size_t index = 0; index < argValue.size(); ++index) {
                    Variable item(element);
                    if (auto error = packValue(argValue[index], element, item); !error.empty()) {
                        return "item " + std::to_string(index + 1) + " " + error;
                    }
                    (*array)[static_cast<std::uint32_t>(index)] = item;
                }
                argOut.SetArray(std::move(array));
                return {};
            }
            switch (argType.GetUnmangledRawType()) {
                case TypeInfo::RawType::kInt:
                    if (argValue.is_number_integer() || (argValue.is_number_float() && std::trunc(argValue.get<double>()) == argValue.get<double>())) {
                        argOut.SetSInt(static_cast<std::int32_t>(argValue.get<double>()));
                        return {};
                    }
                    return "must be a whole number";
                case TypeInfo::RawType::kFloat:
                    if (argValue.is_number()) {
                        argOut.SetFloat(argValue.get<float>());
                        return {};
                    }
                    return "must be a number";
                case TypeInfo::RawType::kBool:
                    if (argValue.is_boolean() || argValue.is_number()) {
                        argOut.SetBool(argValue.is_boolean() ? argValue.get<bool>() : argValue.get<double>() != 0.0);
                        return {};
                    }
                    return "must be true or false";
                case TypeInfo::RawType::kString:
                    if (argValue.is_string() && argValue.get_ref<const std::string&>().size() <= STRING_MAX) {
                        argOut.SetString(argValue.get_ref<const std::string&>());
                        return {};
                    }
                    if (argValue.is_number()) {
                        argOut.SetString(argValue.dump());
                        return {};
                    }
                    return "must be text of at most 4000 characters";
                case TypeInfo::RawType::kObject: {
                    auto* type = argType.GetTypeInfo();
                    if (argValue.is_null()) {
                        argOut = Variable(argType);
                        return {};
                    }
                    auto* form = ScriptRpc::formOf(argValue);
                    if (!type) {
                        return "has a type the game cannot fill";
                    }
                    if (!form) {
                        return std::string("must be a ") + type->GetName() + " loaded in this game ({plugin, id})";
                    }
                    return packForm(*form, *type, argOut);
                }
                default:
                    return "has a type the game cannot fill";
            }
        }

        // The arguments of one call, copied into the stack frame the virtual machine builds for it.
        class Arguments final : public RE::BSScript::IFunctionArguments {
        public:
            explicit Arguments(std::vector<Variable> argValues) : values(std::move(argValues)) {}

            // The virtual machine asks for the values once, when it builds the call.
            bool operator()(RE::BSScrapArray<Variable>& argDestination) const override {
                argDestination.resize(static_cast<std::uint32_t>(values.size()));
                for (std::size_t index = 0; index < values.size(); ++index) {
                    argDestination[static_cast<std::uint32_t>(index)] = values[index];
                }
                return true;
            }

        private:
            std::vector<Variable> values;
        };

        // Callback of a dispatched call: reads the returned value on the virtual machine's thread, then hands it to
        // the game thread, unless a load came in between.
        class Returned final : public RE::BSScript::IStackCallbackFunctor {
        public:
            explicit Returned(std::function<void(nlohmann::json)> argDone) : done(std::move(argDone)), epoch(LoadEpoch::ready()) {}

            // Called once with the function's return value (None for a function that returns nothing).
            void operator()(Variable argResult) override {
                auto value = valueOf(argResult);
                GameTask::add(SKSE::GetTaskInterface(), [work = std::move(done), value = std::move(value), loaded = epoch]() mutable {
                    if (LoadEpoch::isReady(loaded)) {
                        work(std::move(value));
                    }
                });
            }

            // No object is bound to this callback.
            void SetObject(const ObjectPtr&) override {}

        private:
            std::function<void(nlohmann::json)> done;
            std::uint64_t epoch;
        };

        // A call ready to dispatch, or why it cannot be: the code (unknown_script, unknown_function, bad_args,
        // bad_self) and a readable message.
        struct PreparedCall {
            std::string code;
            std::string message;
            std::string script;
            std::string function;
            ObjectPtr self;
            std::vector<Variable> args;
        };

        // Checks {script, function, self, args} against the live signature and builds the typed arguments.
        PreparedCall prepare(const nlohmann::json& argCall) {
            PreparedCall call;
            const auto script = nameOf(argCall.value("script", nlohmann::json()));
            const auto function = nameOf(argCall.value("function", nlohmann::json()));
            const auto args = argCall.value("args", nlohmann::json::array());
            const auto selfValue = argCall.value("self", nlohmann::json());
            if (!script || !function || !args.is_array() || args.size() > ScriptRpc::MAX_ARGS) {
                call.code = "bad_params";
                call.message = "script and function must be Papyrus names and args a list of at most 16 values.";
                return call;
            }
            call.script = *script;
            call.function = *function;
            const auto type = classNamed(*script);
            if (!type) {
                call.code = "unknown_script";
                call.message = "No Papyrus script named " + *script + " is loaded in this game.";
                return call;
            }
            const bool isStatic = selfValue.is_null();
            auto* found = functionOf(*type, *function, isStatic);
            if (!found) {
                auto* other = functionOf(*type, *function, !isStatic);
                call.code = other ? "bad_self" : "unknown_function";
                call.message = other ? (isStatic ? *script + "." + *function + " is not global: give self (the form to call it on)." :
                                                   *script + "." + *function + " is global: leave self out.") :
                                       *script + " has no function " + *function + ".";
                return call;
            }
            const auto signature = signatureOf(*found);
            if (args.size() != found->GetParamCount()) {
                call.code = "bad_args";
                call.message = *script + "." + *function + " takes " + std::to_string(found->GetParamCount()) + " arguments, " +
                               std::to_string(args.size()) + " given: " + signature;
                return call;
            }
            for (std::uint32_t index = 0; index < found->GetParamCount(); ++index) {
                RE::BSFixedString name;
                TypeInfo paramType;
                found->GetParam(index, name, paramType);
                Variable value(paramType);
                if (auto error = packValue(args[index], paramType, value); !error.empty()) {
                    call.code = "bad_args";
                    call.message = "Argument " + std::to_string(index + 1) + " (" + name.c_str() + ") " + error + ": " + signature;
                    call.args.clear();
                    return call;
                }
                call.args.push_back(std::move(value));
            }
            if (!isStatic) {
                auto* form = ScriptRpc::formOf(selfValue);
                if (!form) {
                    call.code = "bad_self";
                    call.message = "self must be a form loaded in this game ({plugin, id}).";
                    return call;
                }
                Variable self(TypeInfo(type->GetRawType()));
                if (auto error = packForm(*form, *type, self); !error.empty()) {
                    call.code = "bad_self";
                    call.message = "self " + error + " (needed for " + *script + "." + *function + ").";
                    return call;
                }
                call.self = self.GetObject();
            }
            return call;
        }

        // Dispatches a prepared call; argDone runs on the game thread with its return value. False when the virtual
        // machine refused it.
        bool dispatch(PreparedCall& argCall, std::function<void(nlohmann::json)> argDone) {
            auto* vm = machine();
            if (!vm) {
                return false;
            }
            RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback{new Returned(std::move(argDone))};
            auto* args = new Arguments(std::move(argCall.args));
            const RE::BSFixedString function(argCall.function.c_str());
            if (argCall.self) {
                return vm->DispatchMethodCall(argCall.self, function, args, callback);
            }
            return vm->DispatchStaticCall(RE::BSFixedString(argCall.script.c_str()), function, args, callback);
        }

        // Loose equality for watch conditions: numbers by value, text ignoring case, forms by plugin and id.
        bool equalValues(const nlohmann::json& argLeft, const nlohmann::json& argRight) {
            if (argLeft.is_number() || argLeft.is_boolean()) {
                if (!(argRight.is_number() || argRight.is_boolean())) {
                    return false;
                }
                const auto left = argLeft.is_boolean() ? (argLeft.get<bool>() ? 1.0 : 0.0) : argLeft.get<double>();
                const auto right = argRight.is_boolean() ? (argRight.get<bool>() ? 1.0 : 0.0) : argRight.get<double>();
                return std::fabs(left - right) < 1e-6;
            }
            if (argLeft.is_string() && argRight.is_string()) {
                return Text::folded(argLeft.get<std::string>()) == Text::folded(argRight.get<std::string>());
            }
            if (argLeft.is_object() && argRight.is_object()) {
                return argLeft.value("plugin", "") == argRight.value("plugin", "") && argLeft.value("id", "") == argRight.value("id", "");
            }
            return argLeft.is_null() && argRight.is_null();
        }

        // True when a value counts as true: a non-zero number, true, non-empty text, a form or a non-empty list.
        bool truthy(const nlohmann::json& argValue) {
            if (argValue.is_boolean()) {
                return argValue.get<bool>();
            }
            if (argValue.is_number()) {
                return argValue.get<double>() != 0.0;
            }
            if (argValue.is_string() || argValue.is_array()) {
                return !argValue.empty();
            }
            return argValue.is_object();
        }

        // Collects the Papyrus calls of a condition in reading order ({"call": {...}} operands), up to the limit.
        void collectCalls(const nlohmann::json& argCondition, std::vector<const nlohmann::json*>& argCalls) {
            if (!argCondition.is_object()) {
                return;
            }
            for (const auto* key : {"all", "any"}) {
                if (const auto list = argCondition.find(key); list != argCondition.end() && list->is_array()) {
                    for (const auto& item : *list) {
                        collectCalls(item, argCalls);
                    }
                }
            }
            if (const auto inner = argCondition.find("not"); inner != argCondition.end()) {
                collectCalls(*inner, argCalls);
            }
            for (const auto* key : {"left", "right"}) {
                if (const auto operand = argCondition.find(key); operand != argCondition.end() && operand->is_object() && operand->contains("call")) {
                    argCalls.push_back(&operand->at("call"));
                }
            }
        }

        // Evaluates a condition with the values of its calls in collectCalls order; argNext walks those values.
        bool evaluate(const nlohmann::json& argCondition, const std::vector<nlohmann::json>& argValues, std::size_t& argNext) {
            if (const auto list = argCondition.find("all"); list != argCondition.end()) {
                bool result = true;
                for (const auto& item : *list) {
                    result = evaluate(item, argValues, argNext) && result;
                }
                return result;
            }
            if (const auto list = argCondition.find("any"); list != argCondition.end()) {
                bool result = false;
                for (const auto& item : *list) {
                    result = evaluate(item, argValues, argNext) || result;
                }
                return result;
            }
            if (const auto inner = argCondition.find("not"); inner != argCondition.end()) {
                return !evaluate(*inner, argValues, argNext);
            }
            const auto operand = [&](const char* argKey) -> nlohmann::json {
                const auto found = argCondition.find(argKey);
                if (found == argCondition.end()) {
                    return nullptr;
                }
                if (found->is_object() && found->contains("call")) {
                    return argNext < argValues.size() ? argValues[argNext++] : nlohmann::json(nullptr);
                }
                return found->is_object() && found->contains("value") ? found->at("value") : *found;
            };
            const auto left = operand("left");
            const auto right = operand("right");
            const auto op = argCondition.value("op", std::string());
            if (op.empty()) {
                return truthy(left);
            }
            if (op == "==") {
                return equalValues(left, right);
            }
            if (op == "!=") {
                return !equalValues(left, right);
            }
            if (!left.is_number() || !right.is_number()) {
                return false;
            }
            const auto a = left.get<double>();
            const auto b = right.get<double>();
            return (op == "<" && a < b) || (op == "<=" && a <= b) || (op == ">" && a > b) || (op == ">=" && a >= b);
        }

        // The wire name of a state.
        const char* stateName(int argState) {
            static constexpr const char* NAMES[] = {"running", "done", "failed"};
            return NAMES[argState];
        }
    }

    RE::TESForm* ScriptRpc::formOf(const nlohmann::json& argValue) {
        if (!argValue.is_object()) {
            return nullptr;
        }
        const auto plugin = argValue.value("plugin", nlohmann::json());
        const auto id = argValue.value("id", nlohmann::json());
        if (!plugin.is_string() || !id.is_string()) {
            return nullptr;
        }
        const auto formId = ReferenceResolver::parseRid(id.get_ref<const std::string&>());
        if (!formId) {
            return nullptr;
        }
        if (plugin.get_ref<const std::string&>().empty()) {
            return RE::TESForm::LookupByID(*formId);
        }
        // A load order prefix in the id is dropped: a light plugin keeps its last three digits, any other six.
        auto* data = RE::TESDataHandler::GetSingleton();
        const auto* file = data ? PluginForms::loadedFile(*data, plugin.get_ref<const std::string&>()) : nullptr;
        if (!file) {
            return nullptr;
        }
        const auto localId = *formId & (file->GetCompileIndex() == 0xFE ? 0xFFFu : 0xFFFFFFu);
        return PluginForms::lookup(*data, localId, plugin.get_ref<const std::string&>());
    }

    ScriptRpc& ScriptRpc::get() {
        // One table of calls and watches for the process; game thread only.
        static ScriptRpc instance;
        return instance;
    }

    void ScriptRpc::installRpc() {
        // Every call reads or changes the game, so all run on the game thread as bound tasks.
        auto& dispatcher = RpcDispatcher::get();
        dispatcher.add(CALL_APPLY_METHOD, RpcDispatcher::Thread::BoundTask, applyCall);
        dispatcher.add(CALL_STATUS_METHOD, RpcDispatcher::Thread::BoundTask, callStatus);
        dispatcher.add(CALL_RELEASE_METHOD, RpcDispatcher::Thread::BoundTask, releaseCall);
        dispatcher.add(CONSOLE_METHOD, RpcDispatcher::Thread::BoundTask, runConsole);
        dispatcher.add(DESCRIBE_METHOD, RpcDispatcher::Thread::BoundTask, describe);
        dispatcher.add(WATCH_START_METHOD, RpcDispatcher::Thread::BoundTask, startWatch);
        dispatcher.add(WATCH_STATUS_METHOD, RpcDispatcher::Thread::BoundTask, watchStatus);
        dispatcher.add(WATCH_RELEASE_METHOD, RpcDispatcher::Thread::BoundTask, releaseWatch);
        dispatcher.add(REFS_CHECK_METHOD, RpcDispatcher::Thread::BoundTask, checkRefs);
    }

    void ScriptRpc::onGameStarted() {
        // A running call of the old load still returns, but finds no entry; its value is dropped.
        if (!calls.empty() || !watches.empty()) {
            spdlog::info("script_calls_dropped calls={} watches={} reason=load", calls.size(), watches.size());
        }
        calls.clear();
        watches.clear();
    }

    RpcOutcome ScriptRpc::applyCall(const nlohmann::json& argParams) {
        // The load and id first; the same id in the same load answers its call. Then the signature check and dispatch.
        RpcOutcome refusal;
        const auto session = ScheduleClockRpc::bindSession(argParams, {"call_id", "script", "function", "self", "args"}, refusal);
        if (!session) {
            return refusal;
        }
        const auto id = idOf(argParams, "call_id");
        if (!id) {
            return RpcOutcome::failure("bad_params", "call_id must be 1 to 128 letters, digits, '.', '_', ':' or '-'.");
        }
        auto& self = get();
        if (const auto found = self.calls.find(*id); found != self.calls.end()) {
            if (found->second.session == *session) {
                return callStatus({{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")}, {"call_id", *id}});
            }
            self.calls.erase(found);
        }
        if (self.calls.size() >= MAX_CALLS) {
            return RpcOutcome::failure("busy", "Too many script calls are running.");
        }
        auto prepared = prepare(argParams);
        if (!prepared.code.empty()) {
            spdlog::info("script_call_refused id={} code={} message={}", *id, prepared.code, Text::limit(prepared.message, 200));
            return RpcOutcome::failure(prepared.code, prepared.message);
        }
        Call call;
        call.session = *session;
        call.started = std::chrono::steady_clock::now();
        call.label = prepared.script + "." + prepared.function;
        const bool method = static_cast<bool>(prepared.self);
        const auto callId = *id;
        if (!dispatch(prepared, [callId](nlohmann::json argValue) { get().finishCall(callId, std::move(argValue)); })) {
            spdlog::warn("script_call_refused id={} code=dispatch_failed call={}", callId, call.label);
            return RpcOutcome::failure("dispatch_failed", "The Papyrus virtual machine refused " + call.label + ".");
        }
        spdlog::info("script_call_applied id={} call={} method={} args={}", callId, call.label, method, Text::limit(argParams.at("args").dump(), 200));
        self.calls.emplace(callId, std::move(call));
        return RpcOutcome::success({{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")},
            {"call_id", callId}, {"state", "running"}});
    }

    RpcOutcome ScriptRpc::callStatus(const nlohmann::json& argParams) {
        // An id this load does not hold answers not_held, so the server can tell a lost call from a running one.
        RpcOutcome refusal;
        const auto session = ScheduleClockRpc::bindSession(argParams, {"call_id"}, refusal);
        if (!session) {
            return refusal;
        }
        const auto id = idOf(argParams, "call_id");
        if (!id) {
            return RpcOutcome::failure("bad_params", "call_id must be 1 to 128 letters, digits, '.', '_', ':' or '-'.");
        }
        nlohmann::json answer = {{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")}, {"call_id", *id}};
        auto& self = get();
        const auto found = self.calls.find(*id);
        if (found == self.calls.end() || found->second.session != *session) {
            answer["state"] = "not_held";
            return RpcOutcome::success(answer);
        }
        const auto& call = found->second;
        answer["state"] = stateName(static_cast<int>(call.state));
        if (call.state == State::DONE) {
            answer["result"] = call.result;
        } else if (call.state == State::FAILED) {
            answer["reason"] = call.reason;
        } else {
            answer["running_ms"] = std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now() - call.started).count();
        }
        return RpcOutcome::success(answer);
    }

    RpcOutcome ScriptRpc::releaseCall(const nlohmann::json& argParams) {
        // Releasing an unknown id is not an error: the server may release twice, or after a load.
        RpcOutcome refusal;
        const auto session = ScheduleClockRpc::bindSession(argParams, {"call_id"}, refusal);
        if (!session) {
            return refusal;
        }
        const auto id = idOf(argParams, "call_id");
        if (!id) {
            return RpcOutcome::failure("bad_params", "call_id must be 1 to 128 letters, digits, '.', '_', ':' or '-'.");
        }
        auto& self = get();
        bool released = false;
        if (const auto found = self.calls.find(*id); found != self.calls.end() && found->second.session == *session) {
            if (found->second.state == State::RUNNING) {
                spdlog::info("script_call_released id={} call={} state=running", *id, found->second.label);
            }
            self.calls.erase(found);
            released = true;
        }
        return RpcOutcome::success({{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")},
            {"call_id", *id}, {"released", released}});
    }

    void ScriptRpc::finishCall(const std::string& argId, nlohmann::json argValue) {
        // A released or replaced call has no entry any more; its value is dropped.
        const auto found = calls.find(argId);
        if (found == calls.end() || found->second.state != State::RUNNING) {
            spdlog::info("script_call_returned id={} kept=false", argId);
            return;
        }
        auto& call = found->second;
        call.state = State::DONE;
        call.result = std::move(argValue);
        const auto elapsed = std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now() - call.started).count();
        spdlog::info("script_call_returned id={} call={} ms={} result={}", argId, call.label, elapsed, Text::limit(call.result.dump(), 200));
    }

    RpcOutcome ScriptRpc::runConsole(const nlohmann::json& argParams) {
        // One printable line, with an optional selected reference, as if typed in the console with it clicked.
        RpcOutcome refusal;
        const auto session = ScheduleClockRpc::bindSession(argParams, {"call_id", "command", "self"}, refusal);
        if (!session) {
            return refusal;
        }
        const auto id = idOf(argParams, "call_id");
        const auto commandValue = argParams.at("command");
        const auto command = commandValue.is_string() ? ConsoleCommand::consoleLine(commandValue.get<std::string>()) : std::nullopt;
        if (!id || !command) {
            return RpcOutcome::failure("bad_params", "command must be one printable console line of at most 200 characters.");
        }
        RE::TESObjectREFR* selected = nullptr;
        if (const auto& selfValue = argParams.at("self"); !selfValue.is_null()) {
            auto* form = ScriptRpc::formOf(selfValue);
            selected = form ? form->AsReference() : nullptr;
            if (!selected) {
                return RpcOutcome::failure("bad_self", "self must be a placed reference loaded in this game ({plugin, id}).");
            }
        }
        if (!ConsoleCommand::execute(*command, selected)) {
            spdlog::info("script_console_refused id={} command={}", *id, Text::limit(*command, 200));
            return RpcOutcome::failure("console_refused", "The console line could not be run (placeatme with a selected reference is refused; use "
                                                          "the Papyrus PlaceAtMe call).");
        }
        spdlog::info("script_console_run id={} selected={:08X} command={}", *id, selected ? selected->GetFormID() : 0, Text::limit(*command, 200));
        return RpcOutcome::success({{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")}, {"call_id", *id},
            {"ran", true}});
    }

    RpcOutcome ScriptRpc::describe(const nlohmann::json& argParams) {
        // One function's signature, or the script's parent and every function it declares (not its parents').
        RpcOutcome refusal;
        const auto session = ScheduleClockRpc::bindSession(argParams, {"script", "function"}, refusal);
        if (!session) {
            return refusal;
        }
        const auto script = nameOf(argParams.at("script"));
        const auto& functionValue = argParams.at("function");
        const auto function = functionValue.is_null() ? std::optional<std::string>() : nameOf(functionValue);
        if (!script || (!functionValue.is_null() && !function)) {
            return RpcOutcome::failure("bad_params", "script and function must be Papyrus names.");
        }
        const auto type = classNamed(*script);
        if (!type) {
            return RpcOutcome::failure("unknown_script", "No Papyrus script named " + *script + " is loaded in this game.");
        }
        nlohmann::json answer = {{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")},
            {"script", type->GetName()}, {"parent", type->GetParent() ? nlohmann::json(type->GetParent()->GetName()) : nlohmann::json(nullptr)}};
        if (function) {
            auto* found = functionOf(*type, *function, true);
            found = found ? found : functionOf(*type, *function, false);
            if (!found) {
                return RpcOutcome::failure("unknown_function", *script + " has no function " + *function + " (parents included).");
            }
            answer["functions"] = nlohmann::json::array({{{"owner", found->GetObjectTypeName().c_str()}, {"signature", signatureOf(*found)}}});
            return RpcOutcome::success(answer);
        }
        auto list = nlohmann::json::array();
        auto* globals = type->GetGlobalFuncIter();
        for (std::uint32_t index = 0; globals && index < type->GetNumGlobalFuncs() && list.size() < DESCRIBE_MAX; ++index) {
            if (globals[index].func) {
                list.push_back(signatureOf(*globals[index].func));
            }
        }
        auto* members = type->GetMemberFuncIter();
        for (std::uint32_t index = 0; members && index < type->GetNumMemberFuncs() && list.size() < DESCRIBE_MAX; ++index) {
            if (members[index].func) {
                list.push_back(signatureOf(*members[index].func));
            }
        }
        answer["functions"] = std::move(list);
        return RpcOutcome::success(answer);
    }

    RpcOutcome ScriptRpc::startWatch(const nlohmann::json& argParams) {
        // The condition's calls are checked once here, so a bad call is refused now instead of on every round.
        RpcOutcome refusal;
        const auto session = ScheduleClockRpc::bindSession(argParams, {"watch_id", "condition", "poll_ms", "timeout_s"}, refusal);
        if (!session) {
            return refusal;
        }
        const auto id = idOf(argParams, "watch_id");
        const auto& poll = argParams.at("poll_ms");
        const auto& timeout = argParams.at("timeout_s");
        if (!id || !argParams.at("condition").is_object() || !poll.is_number_integer() || !timeout.is_number()) {
            return RpcOutcome::failure("bad_params", "watch_id, condition, poll_ms (integer) and timeout_s are required.");
        }
        auto& self = get();
        if (const auto found = self.watches.find(*id); found != self.watches.end()) {
            if (found->second.session == *session) {
                return watchStatus({{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")}, {"watch_id", *id}});
            }
            self.watches.erase(found);
        }
        if (self.watches.size() >= MAX_WATCHES) {
            return RpcOutcome::failure("busy", "Too many script watches are running.");
        }
        std::vector<const nlohmann::json*> condCalls;
        collectCalls(argParams.at("condition"), condCalls);
        if (condCalls.size() > CONDITION_CALLS_MAX) {
            return RpcOutcome::failure("bad_params", "A condition may make at most 8 Papyrus calls.");
        }
        for (std::size_t index = 0; index < condCalls.size(); ++index) {
            auto prepared = prepare(*condCalls[index]);
            if (!prepared.code.empty()) {
                return RpcOutcome::failure(prepared.code, "Condition call " + std::to_string(index + 1) + ": " + prepared.message);
            }
        }
        Watch watch;
        watch.session = *session;
        watch.condition = argParams.at("condition");
        watch.poll = std::max(MIN_POLL, std::chrono::milliseconds(std::min<std::int64_t>(poll.get<std::int64_t>(), 60000)));
        const auto seconds = std::clamp(timeout.get<double>(), 0.0, static_cast<double>(MAX_WATCH.count()));
        watch.deadline = std::chrono::steady_clock::now() + std::chrono::milliseconds(static_cast<std::int64_t>(seconds * 1000.0));
        watch.round = ++self.watchRounds;
        const auto round = watch.round;
        self.watches.emplace(*id, std::move(watch));
        spdlog::info("script_watch_started id={} calls={} poll_ms={} timeout_s={}", *id, condCalls.size(), self.watches.at(*id).poll.count(), seconds);
        self.pollWatch(*id, round);
        return watchStatus({{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")}, {"watch_id", *id}});
    }

    void ScriptRpc::pollWatch(const std::string& argId, std::uint64_t argRound) {
        // One round: dispatch every call of the condition (or evaluate at once when it has none), and schedule the
        // next round poll after this one started. A stale round (released, replaced or finished watch) stops here.
        const auto found = watches.find(argId);
        if (found == watches.end() || found->second.round != argRound || found->second.state != State::RUNNING) {
            return;
        }
        auto& watch = found->second;
        // The first round always runs, so a watch with no time (timeout_s 0) evaluates its condition exactly once.
        if (watch.rounds > 0 && std::chrono::steady_clock::now() >= watch.deadline) {
            watch.state = State::FAILED;
            watch.reason = "timeout";
            spdlog::info("script_watch_timeout id={} rounds={} last={}", argId, watch.rounds, Text::limit(watch.last.dump(), 200));
            return;
        }
        std::vector<const nlohmann::json*> condCalls;
        collectCalls(watch.condition, condCalls);
        watch.values.assign(condCalls.size(), nullptr);
        watch.pending = condCalls.size();
        ++watch.rounds;
        const auto round = argRound;
        for (std::size_t index = 0; index < condCalls.size(); ++index) {
            auto prepared = prepare(*condCalls[index]);
            const bool sent = prepared.code.empty() &&
                              dispatch(prepared, [argId, round, index](nlohmann::json argValue) { get().finishWatchValue(argId, round, index, std::move(argValue)); });
            if (!sent) {
                // A form the condition names can unload or be deleted between rounds; that is a failed watch.
                watch.state = State::FAILED;
                watch.reason = prepared.code.empty() ? "dispatch_failed" : prepared.code + ": " + prepared.message;
                spdlog::info("script_watch_failed id={} reason={}", argId, Text::limit(watch.reason, 200));
                return;
            }
        }
        if (condCalls.empty()) {
            finishWatchValue(argId, round, 0, nullptr);
        }
        // The next round is queued from a short-lived waiting thread, as SmartWait waits, and runs as a game task.
        std::thread([argId, round, poll = watch.poll, epoch = LoadEpoch::ready()]() {
            std::this_thread::sleep_for(poll);
            GameTask::add(SKSE::GetTaskInterface(), [argId, round, epoch]() {
                if (LoadEpoch::isReady(epoch)) {
                    auto& self = get();
                    const auto found = self.watches.find(argId);
                    if (found == self.watches.end() || found->second.round != round) {
                        return;
                    }
                    // A round whose calls are still running is started again as soon as they return.
                    if (found->second.pending > 0) {
                        found->second.due = true;
                        return;
                    }
                    found->second.round = ++self.watchRounds;
                    self.pollWatch(argId, found->second.round);
                }
            });
        }).detach();
    }

    void ScriptRpc::finishWatchValue(const std::string& argId, std::uint64_t argRound, std::size_t argIndex, nlohmann::json argValue) {
        // Once every call of the round returned, the condition is evaluated; met ends the watch.
        const auto found = watches.find(argId);
        if (found == watches.end() || found->second.round != argRound || found->second.state != State::RUNNING) {
            return;
        }
        auto& watch = found->second;
        if (argIndex < watch.values.size()) {
            watch.values[argIndex] = std::move(argValue);
            watch.pending = watch.pending > 0 ? watch.pending - 1 : 0;
        }
        if (watch.pending > 0) {
            return;
        }
        watch.last = watch.values;
        std::size_t next = 0;
        if (evaluate(watch.condition, watch.values, next)) {
            watch.state = State::DONE;
            spdlog::info("script_watch_met id={} rounds={} values={}", argId, watch.rounds, Text::limit(watch.last.dump(), 200));
            return;
        }
        if (std::chrono::steady_clock::now() >= watch.deadline) {
            watch.state = State::FAILED;
            watch.reason = "timeout";
            spdlog::info("script_watch_timeout id={} rounds={} last={}", argId, watch.rounds, Text::limit(watch.last.dump(), 200));
            return;
        }
        // A round that ran past its poll time starts the next one at once.
        if (watch.due) {
            watch.due = false;
            watch.round = ++watchRounds;
            pollWatch(argId, watch.round);
        }
    }

    RpcOutcome ScriptRpc::watchStatus(const nlohmann::json& argParams) {
        // running, met (state "done") or failed with its reason, and the values of the last complete round.
        RpcOutcome refusal;
        const auto session = ScheduleClockRpc::bindSession(argParams, {"watch_id"}, refusal);
        if (!session) {
            return refusal;
        }
        const auto id = idOf(argParams, "watch_id");
        if (!id) {
            return RpcOutcome::failure("bad_params", "watch_id must be 1 to 128 letters, digits, '.', '_', ':' or '-'.");
        }
        nlohmann::json answer = {{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")}, {"watch_id", *id}};
        auto& self = get();
        const auto found = self.watches.find(*id);
        if (found == self.watches.end() || found->second.session != *session) {
            answer["state"] = "not_held";
            return RpcOutcome::success(answer);
        }
        auto& watch = found->second;
        // A round whose call never returned (a latent function stuck) must not hold the watch past its time.
        if (watch.state == State::RUNNING && std::chrono::steady_clock::now() >= watch.deadline + std::max<std::chrono::milliseconds>(watch.poll, STUCK_ROUND)) {
            watch.state = State::FAILED;
            watch.reason = "timeout";
            spdlog::info("script_watch_timeout id={} rounds={} pending={}", *id, watch.rounds, watch.pending);
        }
        answer["state"] = watch.state == State::DONE ? "met" : stateName(static_cast<int>(watch.state));
        answer["rounds"] = watch.rounds;
        answer["last"] = watch.last;
        if (watch.state == State::FAILED) {
            answer["reason"] = watch.reason;
        }
        return RpcOutcome::success(answer);
    }

    RpcOutcome ScriptRpc::releaseWatch(const nlohmann::json& argParams) {
        // Stops further rounds; calls already dispatched return into nothing.
        RpcOutcome refusal;
        const auto session = ScheduleClockRpc::bindSession(argParams, {"watch_id"}, refusal);
        if (!session) {
            return refusal;
        }
        const auto id = idOf(argParams, "watch_id");
        if (!id) {
            return RpcOutcome::failure("bad_params", "watch_id must be 1 to 128 letters, digits, '.', '_', ':' or '-'.");
        }
        auto& self = get();
        bool released = false;
        if (const auto found = self.watches.find(*id); found != self.watches.end() && found->second.session == *session) {
            self.watches.erase(found);
            released = true;
        }
        return RpcOutcome::success({{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")},
            {"watch_id", *id}, {"released", released}});
    }

    RpcOutcome ScriptRpc::checkRefs(const nlohmann::json& argParams) {
        // A runtime (FF) id can be reused by another form after a load, so a ref given with its base is "replaced"
        // when the form there now has another base.
        RpcOutcome refusal;
        const auto session = ScheduleClockRpc::bindSession(argParams, {"refs"}, refusal);
        if (!session) {
            return refusal;
        }
        const auto& refs = argParams.at("refs");
        if (!refs.is_array() || refs.size() > 64) {
            return RpcOutcome::failure("bad_params", "refs must be a list of at most 64 forms.");
        }
        auto states = nlohmann::json::array();
        for (const auto& entry : refs) {
            auto* form = ScriptRpc::formOf(entry);
            auto* reference = form ? form->AsReference() : nullptr;
            std::string state = "ok";
            if (!form) {
                state = "missing";
            } else if (form->IsDeleted() || (reference && reference->IsMarkedForDeletion())) {
                state = "deleted";
            } else if (entry.contains("base")) {
                // The id was a reference of that base; after a load it may name another form, even of another type.
                auto* base = ScriptRpc::formOf(entry.at("base"));
                if (!reference || !base || reference->GetBaseObject() != base) {
                    state = "replaced";
                }
            }
            if (state == "ok" && reference && reference->IsDisabled()) {
                state = "disabled";
            }
            states.push_back({{"plugin", entry.value("plugin", "")}, {"id", entry.value("id", "")}, {"state", state}});
        }
        return RpcOutcome::success({{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")}, {"refs", states}});
    }
}
